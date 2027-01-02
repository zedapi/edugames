import './bootstrap';
import Alpine from 'alpinejs';
import './layout/stores';
import './components/premium-offer-modal';
import { readMigrated } from './lib/storage-migration';
import { mergeServerErrors, notifyBuilderError, preventImplicitSubmit, revealBuilderError, serverErrorEntries, sortBuilderErrors, waitForPendingWrites } from './lib/builder-error-reveal';
import { formatMoney, MINOR_SCALE } from './lib/money';
import { clearPendingSecurityAction } from './lib/pending-security-action';
import { localeHrefWithSearch } from './lib/locale-href';
import { watchTemporaryImage } from './lib/media-upload-state';
import { keepTypedPage } from './lib/typed-page';
import { createContentProtection } from './lib/content-protection';
import { ignoreEarlyPresses } from './lib/result-window';
import { isPlayableQuizQuestion, playableQuizQuestionCount } from './lib/online-quiz-playable';
import { choosePlural } from './lib/plural-choice';
import { isCsrfMismatch, noteServerContact, refreshCsrfToken, sendWithCsrfRetry, watchCsrfTokenIdleRefresh } from './lib/csrf-session';

window.typedPage = { keepTypedPage };
window.builderErrorReveal = { mergeServerErrors, notifyBuilderError, preventImplicitSubmit, revealBuilderError, serverErrorEntries, sortBuilderErrors, waitForPendingWrites };

window.Alpine = Alpine;

// Force any input flagged with `data-lowercase` to lower-case as the user types,
// preserving the caret position. Runs in the capture phase so the value is already
// lower-cased before Alpine's x-model reads it. Used by the auth username fields so
// the visible value always matches the lower-cased value stored/looked-up server-side.
document.addEventListener('input', (event) => {
    const el = event.target;
    if (!(el instanceof HTMLInputElement) || el.dataset.lowercase === undefined) {
        return;
    }
    const lowered = el.value.toLowerCase();
    if (lowered !== el.value) {
        const start = el.selectionStart;
        const end = el.selectionEnd;
        el.value = lowered;
        try {
            el.setSelectionRange(start, end);
        } catch (_) {
            // Some input types don't support setSelectionRange; the value is still lower-cased.
        }
    }
}, true);

const copyToClipboard = (value) => navigator.clipboard.writeText(String(value || ''));

const patchSetVisibility = async (url, visibility) => {
    const response = await fetch(String(url || ''), {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        },
        body: JSON.stringify({ visibility }),
    });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(payload.message || '');
    }

    return payload;
};

// One roving-focus handler for every `<x-ui.tabs>` rail that owns panels. The
// component binds it itself, so no call site can ship a tablist whose inactive
// tabs are out of the tab order with no key that reaches them.
window.edugamesTabKeydown = (event) => {
    const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];

    if (!keys.includes(event.key)) {
        return;
    }

    const trigger = event.currentTarget;
    const tabList = trigger instanceof HTMLElement ? trigger.closest('[role="tablist"]') : null;
    const buttons = tabList ? Array.from(tabList.querySelectorAll('[role="tab"]')) : [];
    const current = buttons.indexOf(trigger);

    if (buttons.length === 0 || current < 0) {
        return;
    }

    event.preventDefault();

    const target = buttons[{
        ArrowLeft: (current - 1 + buttons.length) % buttons.length,
        ArrowRight: (current + 1) % buttons.length,
        Home: 0,
        End: buttons.length - 1,
    }[event.key]];

    target.focus();
    target.click();
};

window.blogReaction = (config = {}) => ({
    likes: Number(config.likes) || 0,
    dislikes: Number(config.dislikes) || 0,
    mine: [1, -1].includes(Number(config.mine)) ? Number(config.mine) : 0,
    pending: false,
    error: false,

    async react(value) {
        if (this.pending) {
            return;
        }

        const snapshot = { likes: this.likes, dislikes: this.dislikes, mine: this.mine };

        this.pending = true;
        this.error = false;
        this.applyOptimistic(value);

        try {
            const response = await fetch(String(config.url || ''), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
                body: JSON.stringify({ value }),
            });
            const payload = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error('');
            }

            // The count the reader ends on is the server's, never the guess.
            this.likes = Number(payload?.data?.likes) || 0;
            this.dislikes = Number(payload?.data?.dislikes) || 0;
            this.mine = [1, -1].includes(Number(payload?.data?.mine)) ? Number(payload.data.mine) : 0;
        } catch (e) {
            this.likes = snapshot.likes;
            this.dislikes = snapshot.dislikes;
            this.mine = snapshot.mine;
            this.error = true;
        } finally {
            this.pending = false;
        }
    },

    applyOptimistic(value) {
        if (this.mine === value) {
            this.bump(value, -1);
            this.mine = 0;

            return;
        }

        if (this.mine !== 0) {
            this.bump(this.mine, -1);
        }

        this.bump(value, 1);
        this.mine = value;
    },

    bump(value, delta) {
        if (value === 1) {
            this.likes = Math.max(0, this.likes + delta);

            return;
        }

        this.dislikes = Math.max(0, this.dislikes + delta);
    },
});

window.gameHubSetCard = (config = {}) => ({
    menuOpen: false,
    toggling: false,
    visibility: config.visibility === 'public' ? 'public' : 'private',
    activeTab: ['me', 'private'].includes(config.activeTab) ? config.activeTab : 'public',
    syncVisibility(detail = {}) {
        if (config.setKey && String(detail.key || '') === String(config.setKey)) {
            this.visibility = detail.visibility === 'private' ? 'private' : 'public';
        }
    },
    async copyLink(url) {
        try {
            await copyToClipboard(url);
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'success', message: config.linkCopiedMessage || 'Link copied.' },
            }));
            this.menuOpen = false;
        } catch (_) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'danger', message: config.copyFailedMessage || 'Action could not be completed.' },
            }));
        }
    },
    // Falls back to the server check when a hub does not publish the counts.
    isBelowPublicMinimum() {
        const minItems = Number(config.publicMinItems);
        const itemsCount = Number(config.itemsCount);

        return Number.isFinite(minItems) && Number.isFinite(itemsCount) && itemsCount < minItems;
    },
    async changeVisibility(nextVisibility, url) {
        const targetVisibility = nextVisibility === 'private' ? 'private' : 'public';

        if (this.toggling || this.visibility === targetVisibility) {
            return;
        }

        // GameContentService::visibilityForItemCount() remains the authoritative
        // gate; this only avoids a round-trip that would come back as a 422.
        if (targetVisibility === 'public' && this.isBelowPublicMinimum()) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'warning', message: config.publicRequiresMinMessage || config.copyFailedMessage || 'Action could not be completed.' },
            }));
            this.menuOpen = false;

            return;
        }

        this.toggling = true;

        try {
            const payload = await patchSetVisibility(url, targetVisibility);

            this.visibility = String(payload?.data?.visibility || targetVisibility) === 'private' ? 'private' : 'public';
            this.menuOpen = false;
            window.dispatchEvent(new CustomEvent('hub-set-visibility', {
                detail: { key: String(config.setKey || ''), visibility: this.visibility },
            }));

            if (['public', 'private'].includes(this.activeTab) && this.activeTab !== this.visibility) {
                window.location.reload();
                return;
            }

            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'success',
                    message: payload.message || config.visibilityUpdatedMessage || 'Visibility updated.',
                },
            }));
        } catch (error) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'danger', message: error?.message || config.visibilityFailedMessage || config.copyFailedMessage || 'Visibility could not be updated.' },
            }));
        } finally {
            this.toggling = false;
        }
    },
});

window.speedReadingPassageCard = (config = {}) => ({
    menuOpen: false,
    menuId: `passage-card-menu-${String(config.passageKey || Math.random().toString(36).slice(2, 8))}`,
    openMenu() {
        this.menuOpen = true;
        this.$nextTick(() => this.$refs.firstMenuItem?.focus());
    },
    closeMenu(restoreFocus = false) {
        this.menuOpen = false;

        if (restoreFocus) {
            this.$nextTick(() => this.$refs.menuTrigger?.focus());
        }
    },
    toggleMenu() {
        if (this.menuOpen) {
            this.closeMenu(true);

            return;
        }

        this.openMenu();
    },
    async copyLink(url) {
        try {
            await copyToClipboard(url);
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'success', message: config.linkCopiedMessage || 'Link copied.' },
            }));
        } catch (_) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'danger', message: config.copyFailedMessage || 'Action could not be completed.' },
            }));
        }

        this.closeMenu();
    },
    requestDelete() {
        this.closeMenu();
        window.dispatchEvent(new CustomEvent('open-passage-delete', {
            detail: { url: config.deleteUrl || '', title: config.title || '' },
        }));
    },
});

window.materialsTabbedPage = (config = {}) => ({
    activeTab: ['public', 'mine'].includes(config.initialTab) ? config.initialTab : 'public',
    loading: false,
    routes: config.routes || {},
    labels: config.labels || {},
    panelUrl(tab) {
        return String(this.routes[tab] || this.routes.public || '');
    },
    activeLabel(key) {
        return String(this.labels?.[this.activeTab]?.[key] || '');
    },
    async selectTab(tab) {
        if (!['public', 'mine'].includes(tab) || this.activeTab === tab || this.loading) {
            return;
        }

        await this.loadUrl(this.panelUrl(tab), tab);
    },
    async loadUrl(url, tab = this.activeTab) {
        const targetUrl = String(url || '');

        if (targetUrl === '' || this.loading) {
            return;
        }

        this.loading = true;

        try {
            const nextUrl = new URL(targetUrl, window.location.origin);
            const panelUrl = new URL(nextUrl);
            panelUrl.searchParams.set('panel', '1');

            const response = await fetch(panelUrl, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html',
                    'X-Materials-Panel': '1',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
            });

            if (!response.ok) {
                throw new Error('Materials panel failed.');
            }

            this.activeTab = ['public', 'mine'].includes(tab) ? tab : this.activeTab;
            this.$refs.panel.innerHTML = await response.text();
            Alpine.initTree(this.$refs.panel);
            nextUrl.searchParams.delete('panel');
            window.history.replaceState({}, '', nextUrl);
        } catch (_) {
            window.location.assign(targetUrl);
        } finally {
            this.loading = false;
        }
    },
    handlePanelClick(event) {
        const link = event.target instanceof Element
            ? event.target.closest('a[href]')
            : null;

        if (!(link instanceof HTMLAnchorElement)) {
            return;
        }

        const url = new URL(link.href, window.location.origin);
        const route = url.pathname;
        const mineRoute = new URL(this.panelUrl('mine'), window.location.origin).pathname;
        const publicRoute = new URL(this.panelUrl('public'), window.location.origin).pathname;

        if (route !== mineRoute && route !== publicRoute) {
            return;
        }

        event.preventDefault();
        this.loadUrl(url.toString(), route === mineRoute ? 'mine' : 'public');
    },
});

// Page-level state for a game hub: the shared delete modal + the quick
// "edit details" (title/description) modal opened from a set card menu.
window.gameHubPage = (config = {}) => ({
    // ── Client-side tab toggle (public / my sets) ──────────────────────────
    // Both panels are server-rendered in one request; switching only flips
    // visibility with no navigation. The active tab is mirrored into the URL
    // (?tab=) so it survives a filter submit or a shared/bookmarked link.
    // Hubs use ?tab=public|me; online-quiz uses ?visibility=public|private.
    tabs: Array.isArray(config.tabs) && config.tabs.length > 0 ? config.tabs : ['public', 'me'],
    tabParam: String(config.tabParam || 'tab'),
    activeTab: (() => {
        const allowed = Array.isArray(config.tabs) && config.tabs.length > 0 ? config.tabs : ['public', 'me'];
        const fromUrl = new URLSearchParams(window.location.search).get(String(config.tabParam || 'tab'));

        if (allowed.includes(fromUrl)) {
            return fromUrl;
        }

        return allowed.includes(config.initialTab) ? config.initialTab : allowed[0];
    })(),
    selectTab(tab) {
        if (!this.tabs.includes(tab) || this.activeTab === tab) {
            return;
        }

        this.activeTab = tab;

        try {
            const url = new URL(window.location.href);
            url.searchParams.set(this.tabParam, tab);
            window.history.replaceState({}, '', url);
        } catch (_) {
            // History API unavailable — the toggle still works client-side.
        }
    },
    tabUrl(url) {
        try {
            const target = new URL(url, window.location.origin);
            target.searchParams.set(this.tabParam, this.activeTab);

            return target.toString();
        } catch (_) {
            return url;
        }
    },
    init() {
        const panelId = window.location.hash.slice(1);

        if (panelId.startsWith('hub-panel-')) {
            this.$nextTick(() => document.getElementById(panelId)?.scrollIntoView({ block: 'start' }));
        }
    },

    // ── Delete confirmation modal ──────────────────────────────────────────
    deleteModalOpen: false,
    deleteAction: '',
    deleteTitle: '',
    openDeleteModal(action, title) {
        this.deleteAction = action;
        this.deleteTitle = title;
        this.deleteModalOpen = true;
    },
    closeDeleteModal() {
        this.deleteModalOpen = false;
        this.deleteAction = '';
        this.deleteTitle = '';
    },

    // ── Quick "edit details" modal ─────────────────────────────────────────
    editMetaOpen: false,
    editMetaAction: '',
    editMetaSaving: false,
    editMetaError: '',
    editMetaForm: { title: '', description: '' },
    editMetaMaxTitle: Number(config.maxTitle) > 0 ? Number(config.maxTitle) : 150,
    editMetaMaxDescription: Number(config.maxDescription) > 0 ? Number(config.maxDescription) : 300,
    openEditMeta(action, title, description) {
        this.editMetaAction = String(action || '');
        this.editMetaForm.title = String(title || '');
        this.editMetaForm.description = String(description || '');
        this.editMetaError = '';
        this.editMetaSaving = false;
        this.editMetaOpen = true;
        this.$nextTick(() => this.$refs.editMetaTitleInput?.focus());
    },
    closeEditMeta() {
        if (this.editMetaSaving) {
            return;
        }
        this.editMetaOpen = false;
        this.editMetaAction = '';
        this.editMetaError = '';
        this.editMetaForm = { title: '', description: '' };
    },
    editMetaDescriptionRequired() {
        return Number(config.descriptionMin ?? 0) > 0;
    },
    async submitEditMeta() {
        if (this.editMetaSaving) {
            return;
        }

        const title = this.editMetaForm.title.trim();

        if (title.length < 3) {
            this.editMetaError = config.titleRequiredMessage || 'Please enter a valid title.';
            return;
        }

        // updateMeta is a second writer of the description column and holds the
        // same floor, so the dialog says so before the post. The floor is per
        // page: the Edu Quiz subject route keeps its own rule, which allows none.
        const descriptionMin = Number(config.descriptionMin ?? 0);

        if (descriptionMin > 0 && this.editMetaForm.description.trim().length < descriptionMin) {
            this.editMetaError = config.descriptionMinMessage || '';
            return;
        }

        this.editMetaSaving = true;
        this.editMetaError = '';

        try {
            const response = await fetch(this.editMetaAction, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
                body: JSON.stringify({ title, description: this.editMetaForm.description.trim() }),
            });
            const payload = await response.json().catch(() => ({}));

            if (!response.ok) {
                const firstError = payload?.errors ? Object.values(payload.errors)[0]?.[0] : '';
                throw new Error(payload.message || firstError || config.actionFailedMessage || 'Action could not be completed.');
            }

            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'success', message: payload.message || config.metaUpdatedMessage || 'Details updated.' },
            }));

            // Reload so the card's title/description reflect the saved values.
            window.location.reload();
        } catch (error) {
            this.editMetaError = error?.message || config.actionFailedMessage || 'Action could not be completed.';
            this.editMetaSaving = false;
        }
    },

    // ── Share warning for a set that is not published yet ──────────────────
    // The card dispatches `open-private-share` instead of copying, so the link
    // is never handed over without the teacher knowing it opens only for them.
    privateShareOpen: false,
    privateShareUrl: '',
    privateShareAction: '',
    privateShareKey: '',
    privateShareBelowMinimum: false,
    privateShareMinMessage: '',
    privateSharePublishing: false,
    openPrivateShare(detail = {}) {
        this.privateShareUrl = String(detail.url || '');
        this.privateShareAction = String(detail.action || '');
        this.privateShareKey = String(detail.key || '');
        this.privateShareBelowMinimum = Boolean(detail.belowMinimum);
        this.privateShareMinMessage = String(detail.minMessage || '');
        this.privateSharePublishing = false;
        this.privateShareOpen = true;
    },
    closePrivateShare() {
        if (this.privateSharePublishing) {
            return;
        }

        this.privateShareOpen = false;
    },
    async copyPrivateShare() {
        try {
            await copyToClipboard(this.privateShareUrl);
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'success', message: config.linkCopiedMessage || 'Link copied.' },
            }));
        } catch (_) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'danger', message: config.actionFailedMessage || 'Action could not be completed.' },
            }));
        }

        this.privateShareOpen = false;
    },
    async publishPrivateShare() {
        if (this.privateSharePublishing || this.privateShareBelowMinimum) {
            return;
        }

        this.privateSharePublishing = true;

        // A clipboard write needs the click's transient activation, which the
        // publish round-trip would spend, so the link is copied first.
        const copied = await copyToClipboard(this.privateShareUrl).then(() => true).catch(() => false);

        try {
            const payload = await patchSetVisibility(this.privateShareAction, 'public');

            window.dispatchEvent(new CustomEvent('hub-set-visibility', {
                detail: {
                    key: this.privateShareKey,
                    visibility: String(payload?.data?.visibility || 'public') === 'private' ? 'private' : 'public',
                },
            }));

            this.privateSharePublishing = false;
            this.privateShareOpen = false;
            // Every outcome must say whether the link now on the clipboard is safe to send.
            window.dispatchEvent(new CustomEvent('toast', {
                detail: copied
                    ? { type: 'success', message: config.setPublishedMessage || payload.message || 'Published.' }
                    : { type: 'warning', message: config.publishedNotCopiedMessage || config.actionFailedMessage || 'Action could not be completed.' },
            }));
        } catch (error) {
            const reason = String(error?.message || '') || String(config.actionFailedMessage || '');
            const template = copied ? config.publishFailedCopiedMessage : config.publishFailedNotCopiedMessage;

            this.privateSharePublishing = false;
            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'danger',
                    message: template
                        ? String(template).replace(':reason', reason)
                        : reason || 'Action could not be completed.',
                },
            }));
        }
    },
});

// Set page banner: the page URL is what a teacher copies, so an unpublished set
// offers the publish action right there instead of only on the hub card.
// The set page's publish control (O-372): a labelled button beside Edit, which
// flips the visibility chip in place rather than reloading the page.
window.gameSetPublishNotice = (config = {}) => ({
    publishing: false,
    visibility: String(config.visibility || 'private'),
    canPublish: Boolean(config.canPublish),
    isPublic() {
        return this.visibility === 'public';
    },
    async publish() {
        if (this.publishing || !this.canPublish || this.isPublic()) {
            return;
        }

        this.publishing = true;

        try {
            await patchSetVisibility(config.action, 'public');
            this.visibility = 'public';
            this.publishing = false;
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'success', message: config.publishedMessage || '' },
            }));
        } catch (error) {
            this.publishing = false;
            window.dispatchEvent(new CustomEvent('toast', {
                detail: { type: 'danger', message: error?.message || config.actionFailedMessage || 'Action could not be completed.' },
            }));
        }
    },
});

// Custom scrollable dropdown filter for the game hubs (grade / subject / language),
// replacing native <select> elements. Submits via hidden inputs on the GET form.
window.gameHubFilter = (config = {}) => ({
    grades: Array.isArray(config.grades) ? config.grades : [],
    subjects: Array.isArray(config.subjects) ? config.subjects : [],
    subjectAvailability: (config.subjectAvailability && typeof config.subjectAvailability === 'object' && !Array.isArray(config.subjectAvailability))
        ? config.subjectAvailability
        : {},
    languages: Array.isArray(config.languages) ? config.languages : [],
    labels: config.labels || {},
    grade: String(config.grade ?? ''),
    subject: String(config.subject ?? ''),
    waitingSubject: String(config.waitingSubject ?? ''),
    language: String(config.language ?? ''),
    languageQuery: '',
    // A hub whose own controller reads no `grade_other` parameter must not offer the
    // sentinel: picking it would read as an applied filter that filters nothing.
    allowGradeOther: config.allowGradeOther !== false,
    hasApplied: Boolean(config.hasApplied),
    clearUrl: String(config.clearUrl ?? ''),
    initial: { grade: '', subject: '', language: '' },
    open: { grade: false, subject: false, language: false },
    highlight: { grade: -1, subject: -1, language: -1 },
    uid: `hub-filter-${Math.random().toString(36).slice(2, 8)}`,
    init() {
        this.initial = { grade: this.grade, subject: this.subject, language: this.language };
        // Drop a preselected subject that doesn't belong to the current grade.
        if (this.subject && !this.subjectOptions().some((s) => this.norm(s.id) === this.norm(this.subject))) {
            this.subject = '';
        }
    },
    norm(value) {
        return String(value ?? '').trim();
    },
    // When the server supplies a subject-availability map (grade id -> subject
    // ids that actually have sets) the list is faceted to those subjects, so a
    // chosen grade only ever offers subjects that return results. Without the
    // map it falls back to the academic grade->subject association.
    subjectOptions() {
        if (!this.grade) {
            return [];
        }

        // The Other level has no academic grade->subject association, so its
        // subjects come from the availability map alone (O-366).
        if (this.grade === 'other') {
            const availableIds = new Set((this.subjectAvailability.other || []).map((v) => this.norm(v)));

            return this.subjects.filter((s) => availableIds.has(this.norm(s.id)));
        }

        const faceted = Object.keys(this.subjectAvailability).length > 0;
        const availableIds = faceted
            ? new Set((this.subjectAvailability[this.grade] || []).map((v) => this.norm(v)))
            : null;

        const fallback = this.subjects.find((s) => s?.is_fallback === true);
        const filtered = this.subjects
            .filter((s) => s?.is_fallback !== true)
            .filter((s) => {
                const gradeIds = Array.isArray(s.grade_ids) ? s.grade_ids.map((v) => this.norm(v)).filter(Boolean) : [];
                const academic = gradeIds.length > 0 ? gradeIds.includes(this.grade) : this.norm(s.grade_id) === this.grade;

                return academic && (!faceted || availableIds.has(this.norm(s.id)));
            });

        const fallbackHasContent = !faceted || (availableIds !== null && availableIds.has('other'));

        if (fallback && fallbackHasContent && !filtered.some((s) => this.norm(s.id) === this.norm(fallback.id))) {
            return [...filtered, fallback];
        }

        return filtered;
    },
    gradeLabel() {
        if (this.grade === 'other') {
            return this.labels.gradeOther || '';
        }

        const match = this.grades.find((g) => this.norm(g.id) === this.grade);
        return match ? match.name : (this.labels.allGrades || '');
    },
    subjectLabel() {
        if (!this.grade) {
            return this.labels.selectGradeFirst || '';
        }
        const match = this.subjectOptions().find((s) => this.norm(s.id) === this.subject);
        return match ? match.name : (this.labels.selectSubject || '');
    },
    languageLabel() {
        const match = this.languages.find((l) => this.norm(l.code) === this.language);
        return match ? match.name : (this.labels.allLanguages || '');
    },
    // Only languages that actually have sets are listed, but that can still be a
    // long list, so it is searchable by native name, English name, or code.
    languageOptions() {
        const needle = this.languageQuery.trim().toLowerCase();

        if (!needle) {
            return this.languages;
        }

        return this.languages.filter((l) => `${l.name ?? ''} ${l.english ?? ''} ${l.code ?? ''}`
            .toLowerCase()
            .includes(needle));
    },
    optionsFor(which) {
        if (which === 'grade') {
            return [
                { value: '', label: this.labels.allGrades || '' },
                ...this.grades.map((g) => ({ value: this.norm(g.id), label: g.name })),
                ...(this.allowGradeOther ? [{ value: 'other', label: this.labels.gradeOther || '' }] : []),
            ];
        }

        if (which === 'subject') {
            return [
                { value: '', label: this.labels.selectSubject || '' },
                ...this.subjectOptions().map((s) => ({ value: this.norm(s.id), label: s.name })),
            ];
        }

        const languages = this.languageOptions().map((l) => ({ value: this.norm(l.code), label: l.name }));

        return this.languageQuery.trim() === ''
            ? [{ value: '', label: this.labels.allLanguages || '' }, ...languages]
            : languages;
    },
    optionId(which, index) {
        return `${this.uid}-${which}-option-${index}`;
    },
    openList(which) {
        this.closeAll();
        this.open[which] = true;
        const selected = this.optionsFor(which).findIndex((option) => option.value === this[which]);
        this.highlight[which] = selected >= 0 ? selected : 0;

        if (which === 'language') {
            this.$nextTick(() => this.$refs.languageSearch?.focus());
        }
    },
    toggle(which) {
        if (this.open[which]) {
            this.close(which);
            return;
        }

        this.openList(which);
    },
    close(which, restoreFocus = false) {
        if (!this.open[which]) {
            return;
        }

        this.open[which] = false;
        this.highlight[which] = -1;

        if (restoreFocus) {
            this.$nextTick(() => this.$refs[`${which}Trigger`]?.focus());
        }
    },
    closeAll() {
        ['grade', 'subject', 'language'].forEach((which) => {
            this.open[which] = false;
            this.highlight[which] = -1;
        });
    },
    pick(which, value) {
        if (which === 'grade') {
            this.pickGrade(value);
        } else if (which === 'subject') {
            this.pickSubject(value);
        } else {
            this.pickLanguage(value);
        }

        this.open[which] = false;
        this.highlight[which] = -1;
        this.$nextTick(() => this.$refs[`${which}Trigger`]?.focus());
    },
    onTriggerKeydown(which, event) {
        if (!this.open[which]) {
            if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(event.key)) {
                event.preventDefault();
                this.openList(which);
            }

            return;
        }

        this.onListKeydown(which, event);
    },
    onListKeydown(which, event) {
        const options = this.optionsFor(which);
        const last = options.length - 1;
        const current = this.highlight[which];

        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                this.highlight[which] = Math.min(last, current + 1);
                break;
            case 'ArrowUp':
                event.preventDefault();
                this.highlight[which] = Math.max(0, current - 1);
                break;
            case 'Home':
                event.preventDefault();
                this.highlight[which] = 0;
                break;
            case 'End':
                event.preventDefault();
                this.highlight[which] = last;
                break;
            case 'Enter':
            case ' ':
                if (which === 'language' && event.key === ' ') {
                    return;
                }

                event.preventDefault();

                if (current >= 0 && options[current]) {
                    this.pick(which, options[current].value);
                }
                break;
            case 'Escape':
                event.preventDefault();
                event.stopPropagation();
                this.close(which, true);
                return;
            case 'Tab':
                this.close(which);
                return;
            default:
                return;
        }

        this.$nextTick(() => document.getElementById(this.optionId(which, this.highlight[which]))?.scrollIntoView({ block: 'nearest' }));
    },
    pickGrade(id) {
        this.grade = this.norm(id);
        this.subject = this.subjectOptions().some((s) => this.norm(s.id) === this.waitingSubject) ? this.waitingSubject : '';
        this.open.grade = false;
    },
    pickSubject(id) {
        if (!this.grade) {
            return;
        }
        this.subject = this.norm(id);
        this.waitingSubject = '';
        this.open.subject = false;
    },
    pickLanguage(code) {
        this.language = this.norm(code);
        this.languageQuery = '';
        this.open.language = false;
    },
    isSelected(which, value) {
        return this[which] === this.norm(value);
    },
    anySelected() {
        return this.grade !== '' || this.subject !== '' || this.language !== '';
    },
    isDirty() {
        return this.grade !== this.initial.grade
            || this.subject !== this.initial.subject
            || this.language !== this.initial.language;
    },
    canClear() {
        return this.anySelected() || this.hasApplied;
    },
    clearFilters() {
        if (this.hasApplied) {
            window.location.assign(typeof this.tabUrl === 'function' ? this.tabUrl(this.clearUrl) : this.clearUrl);
            return;
        }
        this.grade = '';
        this.subject = '';
        this.language = '';
        this.closeAll();
    },
});

function initNotificationCodeCopy() {
    if (window.__edugamesNotificationCodeCopyReady) {
        return;
    }

    const roots = Array.from(document.querySelectorAll('[data-notification-code-copy]'));

    if (roots.length === 0) {
        return;
    }

    window.__edugamesNotificationCodeCopyReady = true;

    const copyText = async (text) => {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);
            return;
        }

        const input = document.createElement('textarea');
        input.value = text;
        input.setAttribute('readonly', 'readonly');
        input.style.position = 'fixed';
        input.style.left = '-9999px';
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        document.body.removeChild(input);
    };

    const resolveCode = (target) => (
        target instanceof Element
            ? target.closest('[data-notification-code-copy] code')
            : null
    );

    roots.forEach((root) => {
        const title = String(root.getAttribute('data-copy-title') || '').trim();

        root.querySelectorAll('code').forEach((code) => {
            code.setAttribute('tabindex', '0');
            code.setAttribute('role', 'button');

            if (title !== '') {
                code.setAttribute('title', title);
            }
        });
    });

    document.addEventListener('click', async (event) => {
        const code = resolveCode(event.target);

        if (!(code instanceof HTMLElement)) {
            return;
        }

        const value = String(code.textContent || '').trim();

        if (value === '') {
            return;
        }

        const root = code.closest('[data-notification-code-copy]');
        const successPrefix = String(root?.getAttribute('data-copy-success-prefix') || '').trim();
        const errorMessage = String(root?.getAttribute('data-copy-error') || '').trim();

        try {
            await copyText(value);

            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'success',
                    message: successPrefix !== '' ? `${successPrefix}: ${value}` : value,
                },
            }));
        } catch (_) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'danger',
                    message: errorMessage || 'Copy failed.',
                },
            }));
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }

        const code = resolveCode(event.target);

        if (!(code instanceof HTMLElement)) {
            return;
        }

        event.preventDefault();
        code.click();
    });
}

let appChromeSyncFrame = 0;

const syncAppChromeMetrics = () => {
    const root = document.documentElement;

    if (!root) {
        return;
    }

    const header = document.querySelector('.app-header');
    const headerHeight = Math.max(0, Math.round(header?.offsetHeight || 0));
    const fallbackHeight = headerHeight || 81;

    root.style.setProperty('--app-header-height', `${headerHeight}px`);
    root.style.setProperty('--app-mobile-header-height', `${fallbackHeight}px`);
    root.style.setProperty('--app-header-offset', window.innerWidth < 1280 ? `${fallbackHeight}px` : '0px');
    root.style.setProperty('--app-toast-offset', headerHeight > 0 ? `${Math.max(0, headerHeight - 8)}px` : '0px');
};

const queueAppChromeMetricsSync = () => {
    if (appChromeSyncFrame) {
        window.cancelAnimationFrame(appChromeSyncFrame);
    }

    appChromeSyncFrame = window.requestAnimationFrame(() => {
        appChromeSyncFrame = 0;
        syncAppChromeMetrics();
    });
};

window.__syncAppChromeMetrics = queueAppChromeMetricsSync;

const initLandingScrollRestore = () => {
    const landingRoot = document.querySelector('[data-landing-scroll-restore]');

    if (!(landingRoot instanceof HTMLElement)) {
        return;
    }

    const docLocale = String(document.documentElement.lang || '').trim().split(/[-_]/)[0].toLowerCase();
    const localePrefix = docLocale ? new RegExp(`^/${docLocale}(?=/|$)`, 'i') : null;
    const localeAgnosticPath = (localePrefix ? window.location.pathname.replace(localePrefix, '') : window.location.pathname) || '/';
    const storageKey = `edugames:landing-scroll:${localeAgnosticPath}`;
    const navigationEntry = () => performance.getEntriesByType?.('navigation')?.[0] || null;
    const restoreNavigationTypes = new Set(['reload', 'back_forward']);

    // The landing content scrolls inside the app-shell scroll container, not the
    // window; fall back to window scrolling when the shell is absent.
    const scrollContainer = landingRoot.closest('.app-shell-main');

    const getScrollY = () => (scrollContainer
        ? scrollContainer.scrollTop
        : (window.scrollY || document.documentElement.scrollTop || 0));

    const scrollToY = (y) => {
        if (scrollContainer) {
            scrollContainer.scrollTo({ top: y, left: 0, behavior: 'auto' });
        } else {
            window.scrollTo({ top: y, left: 0, behavior: 'auto' });
        }
    };

    const readStoredY = () => {
        try {
            const stored = Number.parseInt(String(sessionStorage.getItem(storageKey) || ''), 10);

            return Number.isFinite(stored) && stored > 0 ? stored : null;
        } catch (_) {
            return null;
        }
    };

    const writeCurrentY = () => {
        try {
            sessionStorage.setItem(storageKey, String(Math.max(0, Math.round(getScrollY()))));
        } catch (_) {
            // Storage can be unavailable in private or restricted browser modes.
        }
    };

    const restoreStoredY = () => {
        if (window.location.hash) {
            return;
        }

        const navigationType = String(navigationEntry()?.type || 'navigate');

        if (! restoreNavigationTypes.has(navigationType)) {
            return;
        }

        const storedY = readStoredY();

        if (storedY === null) {
            return;
        }

        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => {
                scrollToY(storedY);
            });
        });
    };

    window.addEventListener('pagehide', writeCurrentY, { passive: true });
    window.addEventListener('beforeunload', writeCurrentY, { passive: true });
    window.addEventListener('pageshow', restoreStoredY, { passive: true });
    restoreStoredY();
};

const HOME_TESTIMONIAL_SPEED = 24; // px/s — slow auto-scroll

// JS-driven, seamless-looping testimonial scroller with manual drag control
// (mouse + touch via pointer events). The track content is duplicated x2 in the
// markup, so wrapping the transform offset by half the width loops seamlessly.
const initHomeTestimonialMarquees = () => {
    const marquees = Array.from(document.querySelectorAll('[data-home-testimonial-marquee]'));

    if (marquees.length === 0) {
        return;
    }

    const reduceMotion = typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    marquees.forEach((marquee) => {
        if (!(marquee instanceof HTMLElement) || marquee.dataset.marqueeReady === 'true') {
            return;
        }

        const track = marquee.querySelector('[data-home-testimonial-track]');

        if (!(track instanceof HTMLElement)) {
            return;
        }

        marquee.dataset.marqueeReady = 'true';

        let offset = 0;
        let half = 0;
        let dragging = false;
        let hovering = false;
        let activePointer = null;
        let dragStartX = 0;
        let dragStartOffset = 0;
        let coolUntil = 0;
        let lastTs = 0;

        const measure = () => {
            half = track.scrollWidth / 2;
        };

        const wrap = () => {
            if (half <= 0) {
                return;
            }
            while (offset <= -half) {
                offset += half;
            }
            while (offset > 0) {
                offset -= half;
            }
        };

        const apply = () => {
            track.style.transform = `translate3d(${offset}px, 0, 0)`;
        };

        const onPointerMove = (event) => {
            if (!dragging || event.pointerId !== activePointer) {
                return;
            }
            offset = dragStartOffset + (event.clientX - dragStartX);
            wrap();
            apply();
        };

        const endDrag = (event) => {
            if (!dragging || (activePointer !== null && event.pointerId !== activePointer)) {
                return;
            }
            dragging = false;
            activePointer = null;
            coolUntil = (typeof performance !== 'undefined' ? performance.now() : 0) + 1200;
            marquee.classList.remove('is-dragging');
            window.removeEventListener('pointermove', onPointerMove);
            window.removeEventListener('pointerup', endDrag);
            window.removeEventListener('pointercancel', endDrag);
        };

        const step = (ts) => {
            if (lastTs === 0) {
                lastTs = ts;
            }
            const dt = Math.min(0.05, (ts - lastTs) / 1000);
            lastTs = ts;

            const paused = dragging || hovering || ts < coolUntil || document.visibilityState === 'hidden';

            if (!paused && half > 0) {
                offset -= HOME_TESTIMONIAL_SPEED * dt;
                wrap();
                apply();
            }

            window.requestAnimationFrame(step);
        };

        marquee.addEventListener('pointerdown', (event) => {
            if (event.pointerType === 'mouse' && event.button !== 0) {
                return;
            }
            dragging = true;
            activePointer = event.pointerId;
            dragStartX = event.clientX;
            dragStartOffset = offset;
            marquee.classList.add('is-dragging');
            window.addEventListener('pointermove', onPointerMove, { passive: true });
            window.addEventListener('pointerup', endDrag, { passive: true });
            window.addEventListener('pointercancel', endDrag, { passive: true });
        });

        marquee.addEventListener('pointerenter', (event) => {
            if (event.pointerType === 'mouse') {
                hovering = true;
            }
        });
        marquee.addEventListener('pointerleave', (event) => {
            if (event.pointerType === 'mouse' && !dragging) {
                hovering = false;
            }
        });
        marquee.addEventListener('focusin', () => {
            hovering = true;
        });
        marquee.addEventListener('focusout', () => {
            if (!marquee.matches(':hover')) {
                hovering = false;
            }
        });

        const remeasure = () => {
            measure();
            wrap();
            apply();
        };

        window.addEventListener('resize', remeasure, { passive: true });
        track.querySelectorAll('img').forEach((image) => {
            if (!image.complete) {
                image.addEventListener('load', remeasure, { passive: true, once: true });
            }
        });

        measure();
        apply();

        if (!reduceMotion) {
            window.requestAnimationFrame(step);
        }
    });
};

const initHomeMatchClocks = () => {
    const clocks = Array.from(document.querySelectorAll('[data-home-match-clock]'));

    if (clocks.length === 0) {
        return;
    }

    const format = (totalSeconds) => {
        const safe = Math.max(0, Math.round(totalSeconds));

        return `${String(Math.floor(safe / 60)).padStart(2, '0')}:${String(safe % 60).padStart(2, '0')}`;
    };

    clocks.forEach((clock) => {
        if (!(clock instanceof HTMLElement) || clock.dataset.matchClockReady === 'true') {
            return;
        }

        clock.dataset.matchClockReady = 'true';

        const duration = Math.max(1, Number.parseInt(clock.dataset.homeMatchClock || '270', 10) || 270);
        const reduceMotion = typeof window.matchMedia === 'function'
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (reduceMotion) {
            return;
        }

        let remaining = duration;
        let direction = -1;
        let onScreen = true;
        let lastTs = 0;
        let frame = 0;

        const render = () => {
            clock.textContent = format(remaining);
        };

        const stop = () => {
            if (frame !== 0) {
                window.cancelAnimationFrame(frame);
                frame = 0;
            }

            lastTs = 0;
        };

        const step = (ts) => {
            frame = 0;

            if (!clock.isConnected) {
                return;
            }

            if (lastTs !== 0) {
                remaining += ((ts - lastTs) / 1000) * direction;

                if (remaining <= 0) {
                    remaining = 0;
                    direction = 1;
                } else if (remaining >= duration) {
                    remaining = duration;
                    direction = -1;
                }

                render();
            }

            lastTs = ts;
            frame = window.requestAnimationFrame(step);
        };

        const start = () => {
            if (frame !== 0 || !onScreen || document.visibilityState === 'hidden') {
                return;
            }

            lastTs = 0;
            frame = window.requestAnimationFrame(step);
        };

        if (typeof window.IntersectionObserver === 'function') {
            new window.IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    onScreen = entry.isIntersecting;

                    if (onScreen) {
                        start();
                    } else {
                        stop();
                    }
                });
            }, { threshold: 0 }).observe(clock);
        }

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                stop();
            } else {
                start();
            }
        });

        render();
        start();
    });
};

const initHomePreviewVideos = () => {
    const videos = Array.from(document.querySelectorAll('[data-home-preview-video]'));

    if (videos.length === 0) {
        return;
    }

    const reduceMotion = typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    videos.forEach((video) => {
        if (!(video instanceof HTMLVideoElement) || video.dataset.previewVideoReady === 'true') {
            return;
        }

        video.dataset.previewVideoReady = 'true';

        if (reduceMotion) {
            return;
        }

        let onScreen = false;

        const play = () => {
            if (!onScreen || document.visibilityState === 'hidden') {
                return;
            }

            const started = video.play();

            if (started && typeof started.catch === 'function') {
                started.catch(() => {});
            }
        };

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                video.pause();
            } else {
                play();
            }
        });

        if (typeof window.IntersectionObserver === 'function') {
            new window.IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    onScreen = entry.isIntersecting;

                    if (onScreen) {
                        play();
                    } else {
                        video.pause();
                    }
                });
            }, { threshold: 0 }).observe(video);

            return;
        }

        onScreen = true;
        play();
    });
};

document.addEventListener('DOMContentLoaded', queueAppChromeMetricsSync);
document.addEventListener('DOMContentLoaded', initNotificationCodeCopy);
document.addEventListener('DOMContentLoaded', initHomeTestimonialMarquees);
document.addEventListener('DOMContentLoaded', initHomeMatchClocks);
document.addEventListener('DOMContentLoaded', initHomePreviewVideos);
window.addEventListener('load', queueAppChromeMetricsSync, { passive: true });
window.addEventListener('pageshow', queueAppChromeMetricsSync, { passive: true });
window.addEventListener('pageshow', initHomeTestimonialMarquees, { passive: true });
window.addEventListener('pageshow', initHomeMatchClocks, { passive: true });
window.addEventListener('pageshow', initHomePreviewVideos, { passive: true });
window.addEventListener('resize', queueAppChromeMetricsSync, { passive: true });
window.addEventListener('orientationchange', queueAppChromeMetricsSync, { passive: true });

const avatarRefreshLeadTimeMs = 30 * 1000;

function initGlobalSecurityMeasures() {
    if (window.__EDUGAMES_SECURITY__?.enabled === false || window.__edugamesSecurityReady) {
        return;
    }

    window.__edugamesSecurityReady = true;

    createContentProtection({
        threshold: Number(window.__EDUGAMES_SECURITY__?.threshold) || 160,
    }).start();
}

initGlobalSecurityMeasures();

function initRecaptchaForms() {
    const config = window.__EDUGAMES_RECAPTCHA__ || {};

    if (config.enabled !== true || !config.siteKey || window.__edugamesRecaptchaFormsReady) {
        return;
    }

    window.__edugamesRecaptchaFormsReady = true;

    const waitForRecaptcha = () => new Promise((resolve, reject) => {
        const startedAt = Date.now();
        const timeoutMs = 8000;

        const poll = () => {
            if (window.grecaptcha?.ready && window.grecaptcha?.execute) {
                window.grecaptcha.ready(resolve);
                return;
            }

            if (Date.now() - startedAt > timeoutMs) {
                reject(new Error('recaptcha_unavailable'));
                return;
            }

            window.setTimeout(poll, 100);
        };

        poll();
    });

    const notifyFailure = (form) => {
        const message = config.unavailableMessage || 'Security check failed. Please try again.';

        form.dispatchEvent(new CustomEvent('recaptcha:error', {
            bubbles: true,
            detail: { message },
        }));

        window.dispatchEvent(new CustomEvent('toast', {
            detail: {
                type: 'warning',
                message,
            },
        }));
    };

    document.addEventListener('submit', async (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || !form.matches('[data-recaptcha-action]')) {
            return;
        }

        if (form.dataset.recaptchaVerified === '1') {
            delete form.dataset.recaptchaVerified;
            return;
        }

        event.preventDefault();

        const action = String(form.dataset.recaptchaAction || '').trim();
        const input = form.querySelector('input[name="g-recaptcha-response"]');

        if (!action || !(input instanceof HTMLInputElement)) {
            notifyFailure(form);
            return;
        }

        try {
            await waitForRecaptcha();

            const token = await window.grecaptcha.execute(config.siteKey, { action });

            if (typeof token !== 'string' || token.trim() === '') {
                notifyFailure(form);
                return;
            }

            input.value = token;
            form.dataset.recaptchaVerified = '1';

            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
                return;
            }

            HTMLFormElement.prototype.submit.call(form);
        } catch (_) {
            notifyFailure(form);
        }
    });
}

initRecaptchaForms();

const focusableSelector = 'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

const isHiddenFocusableElement = (element) => {
    if (!(element instanceof HTMLElement)) {
        return true;
    }

    if (element.hidden || element.getAttribute('aria-hidden') === 'true' || element.getAttribute('type') === 'hidden') {
        return true;
    }

    return Boolean(element.closest('[hidden], [aria-hidden="true"], [style*="display: none"]'));
};

const focusableElementsWithin = (container) => {
    if (!(container instanceof HTMLElement)) {
        return [];
    }

    return Array.from(container.querySelectorAll(focusableSelector))
        .filter((element) => !isHiddenFocusableElement(element));
};

let uiModalLockCount = 0;
let uiModalPreviousBodyOverflow = '';
let uiModalSerial = 0;
let uiModalEscapeTarget = null;
const uiModalOpenOrder = [];

// Every dialog on a page listens for Escape on the window, open or not. The one on top
// when the key goes down is the only one it closes: a dialog it uncovers stays open.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    uiModalEscapeTarget = uiModalOpenOrder.at(-1) ?? 0;
    window.setTimeout(() => {
        uiModalEscapeTarget = null;
    }, 0);
}, true);

const leaveUiModalOrder = (id) => {
    const position = uiModalOpenOrder.indexOf(id);

    if (position !== -1) {
        uiModalOpenOrder.splice(position, 1);
    }
};

const acquireUiModalBodyLock = () => {
    if (uiModalLockCount === 0) {
        uiModalPreviousBodyOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
    }

    uiModalLockCount += 1;
};

const releaseUiModalBodyLock = () => {
    uiModalLockCount = Math.max(0, uiModalLockCount - 1);

    if (uiModalLockCount === 0) {
        document.body.style.overflow = uiModalPreviousBodyOverflow;
        uiModalPreviousBodyOverflow = '';
    }
};

window.uiModal = (config = {}) => ({
    open: Boolean(config.open),
    modalActive: false,
    modalId: 0,
    settling: false,
    removed: false,
    returnFocusElement: null,
    closeWatcher: null,
    sync(open) {
        const nextOpen = Boolean(open);

        if (this.removed || nextOpen === this.modalActive) {
            return;
        }

        this.modalActive = nextOpen;

        if (nextOpen) {
            this.returnFocusElement = document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;
            uiModalSerial += 1;
            this.modalId = uiModalSerial;
            uiModalOpenOrder.push(this.modalId);
            acquireUiModalBodyLock();
            this.watchClose();
            this.settle(uiModalSerial);
            this.$nextTick(() => this.focusInitialElement());
            return;
        }

        this.unwatchClose();
        leaveUiModalOrder(this.modalId);
        releaseUiModalBodyLock();

        const returnFocusElement = this.returnFocusElement;
        this.returnFocusElement = null;

        if (config.restoreFocus !== false && returnFocusElement instanceof HTMLElement && document.contains(returnFocusElement)) {
            this.$nextTick(() => returnFocusElement.focus({ preventScroll: true }));
        }
    },
    settle(id) {
        this.settling = true;
        this.$nextTick(() => window.requestAnimationFrame(() => window.setTimeout(() => {
            if (id === this.modalId) {
                this.settling = false;
            }
        }, 1000)));
    },
    requestClose() {
        if (!this.modalActive || (uiModalEscapeTarget !== null && uiModalEscapeTarget !== this.modalId)) {
            return;
        }

        if (typeof config.close === 'function') {
            config.close.call(this);
        }
    },
    watchClose() {
        if (config.closeWatcher !== true || this.closeWatcher || typeof window.CloseWatcher !== 'function') {
            return;
        }

        const watcher = new window.CloseWatcher();

        watcher.addEventListener('close', () => {
            if (this.closeWatcher !== watcher) {
                return;
            }

            this.closeWatcher = null;
            this.requestClose();
        });

        this.closeWatcher = watcher;
    },
    unwatchClose() {
        const watcher = this.closeWatcher;

        if (!watcher) {
            return;
        }

        this.closeWatcher = null;
        watcher.destroy();
    },
    focusInitialElement(attempt = 0) {
        const dialog = this.$refs.dialog;

        if (!(dialog instanceof HTMLElement)) {
            return;
        }

        if (document.activeElement !== dialog && dialog.contains(document.activeElement)) {
            return;
        }

        const focusable = focusableElementsWithin(dialog);
        // A comma list in a single `matches()` is an OR, not a preference order: it returns
        // whichever candidate sits first in the DOM, so a later-authored cancel button loses
        // to any earlier match. Each selector is therefore tried in turn, in the order given.
        const selectors = typeof config.initialFocus === 'string'
            ? config.initialFocus.split(',').map((selector) => selector.trim()).filter(Boolean)
            : [];
        let configuredTarget = null;

        for (const selector of selectors) {
            configuredTarget = focusable.find((element) => element.matches(selector));

            if (configuredTarget) {
                break;
            }
        }

        const target = configuredTarget || focusable[0] || dialog;

        target.focus({ preventScroll: true });

        // The enter transition can still have the dialog hidden on this tick, and focusing a
        // hidden element leaves the caller's focus where it was: outside the dialog, with the
        // trap reading from `body`. Retry on the next frames until the focus lands.
        if (document.activeElement !== target && attempt < 3) {
            window.requestAnimationFrame(() => this.focusInitialElement(attempt + 1));
        }
    },
    trapFocus(event) {
        if (!this.modalActive || !(this.$refs.dialog instanceof HTMLElement)) {
            return;
        }

        const focusable = focusableElementsWithin(this.$refs.dialog);

        if (focusable.length === 0) {
            event.preventDefault();
            this.$refs.dialog.focus({ preventScroll: true });
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        const active = document.activeElement;

        if (event.shiftKey && (active === first || !this.$refs.dialog.contains(active))) {
            event.preventDefault();
            last.focus();
            return;
        }

        if (!event.shiftKey && (active === last || !this.$refs.dialog.contains(active))) {
            event.preventDefault();
            first.focus();
        }
    },
    destroy() {
        this.removed = true;
        this.unwatchClose();

        if (this.modalActive) {
            this.modalActive = false;
            leaveUiModalOrder(this.modalId);
            releaseUiModalBodyLock();
        }
    },
});

document.addEventListener('alpine:init', () => {
    Alpine.store('toasts', {
        items: [],
        nextId: 1,
        defaultDuration: 8000,
        mutate(id, callback) {
            let nextItem = null;

            this.items = this.items.map((toast) => {
                if (toast.id !== id) {
                    return toast;
                }

                nextItem = callback({ ...toast }) || toast;

                return nextItem;
            });

            return nextItem;
        },
        push(toast = {}) {
            const type = this.normalizeType(toast.type);
            const title = typeof toast.title === 'string' ? toast.title.trim() : '';
            const message = typeof toast.message === 'string' ? toast.message.trim() : '';

            if (message === '') {
                return null;
            }

            const action = this.normalizeAction(toast.action, message);

            const duplicate = this.items.find((item) => (
                item.visible
                && item.type === type
                && item.title === title
                && item.message === message
            ));

            if (duplicate) {
                const refreshedAt = Date.now();
                const refreshed = Number(toast.duration) === 0
                    ? 0
                    : Math.max(1500, Number(toast.duration || duplicate.duration || this.defaultDuration));

                this.items = [
                    {
                        ...duplicate,
                        title,
                        action,
                        duration: refreshed,
                        remaining: refreshed,
                        progress: refreshed > 0 ? 100 : 0,
                        paused: false,
                        visible: true,
                        lastTickAt: refreshedAt,
                    },
                    ...this.items.filter((item) => item.id !== duplicate.id),
                ];

                return duplicate.id;
            }

            const id = this.nextId++;
            const duration = Number(toast.duration) === 0 ? 0 : Math.max(1500, Number(toast.duration || this.defaultDuration));
            const item = {
                id,
                type,
                title,
                message,
                action,
                visible: true,
                duration,
                remaining: duration,
                progress: 100,
                paused: false,
                startedAt: Date.now(),
                lastTickAt: Date.now(),
                timerId: null,
            };

            this.items.unshift(item);

            if (duration > 0) {
                this.schedule(item);
            }

            return id;
        },
        schedule(item) {
            const startedAt = Date.now();
            const timerId = window.setInterval(() => {
                const current = this.items.find((toast) => toast.id === item.id);

                if (!current) {
                    window.clearInterval(timerId);
                    return;
                }

                if (current.paused) {
                    this.mutate(item.id, (toast) => ({
                        ...toast,
                        lastTickAt: Date.now(),
                    }));

                    return;
                }

                const now = Date.now();
                const elapsed = Math.max(0, now - Number(current.lastTickAt || now));
                const remaining = Math.max(0, Number(current.remaining || 0) - elapsed);
                const progress = Number(current.duration || 0) > 0
                    ? Math.max(0, Math.min(100, (remaining / Number(current.duration)) * 100))
                    : 0;

                this.mutate(item.id, (toast) => ({
                    ...toast,
                    lastTickAt: now,
                    remaining,
                    progress,
                }));

                if (remaining <= 0) {
                    this.remove(item.id);
                }
            }, 50);

            this.mutate(item.id, (toast) => ({
                ...toast,
                startedAt,
                lastTickAt: startedAt,
                progress: toast.duration > 0
                    ? Math.max(0, Math.min(100, (toast.remaining / toast.duration) * 100))
                    : 0,
                timerId,
            }));
        },
        pause(id) {
            this.mutate(id, (toast) => ({
                ...toast,
                paused: true,
                lastTickAt: Date.now(),
            }));
        },
        resume(id) {
            this.mutate(id, (toast) => ({
                ...toast,
                paused: false,
                lastTickAt: Date.now(),
            }));
        },
        remove(id) {
            const item = this.items.find((toast) => toast.id === id);

            if (!item) {
                return;
            }

            window.clearInterval(item.timerId);
            this.mutate(id, (toast) => ({
                ...toast,
                visible: false,
            }));
            window.setTimeout(() => {
                this.items = this.items.filter((toast) => toast.id !== id);
            }, 250);
        },
        normalizeType(type) {
            if (['success', 'warning', 'primary', 'danger'].includes(type)) {
                return type;
            }

            if (type === 'error') {
                return 'danger';
            }

            return 'primary';
        },
        title(type) {
            return {
                success: 'Success',
                warning: 'Warning',
                danger: 'Error',
                primary: 'Info',
            }[this.normalizeType(type)];
        },
        cardClass(type) {
            return {
                success: 'border-success-200 bg-success-50 text-success-950 ring-success-100 dark:border-success-500/30 dark:bg-success-500/15 dark:text-success-50 dark:ring-success-500/20',
                warning: 'border-warning-200 bg-warning-50 text-warning-950 ring-warning-100 dark:border-warning-500/30 dark:bg-warning-500/15 dark:text-warning-50 dark:ring-warning-500/20',
                danger: 'border-error-200 bg-error-50 text-error-950 ring-error-100 dark:border-error-500/30 dark:bg-error-500/15 dark:text-error-50 dark:ring-error-500/20',
                primary: 'border-brand-200 bg-brand-50 text-brand-950 ring-brand-100 dark:border-brand-500/30 dark:bg-brand-500/15 dark:text-brand-50 dark:ring-brand-500/20',
            }[this.normalizeType(type)];
        },
        iconClass(type) {
            return {
                success: 'bg-success-600 text-white ring-success-700/10 dark:bg-success-500 dark:text-white dark:ring-success-300/20',
                warning: 'bg-warning-600 text-white ring-warning-700/10 dark:bg-warning-500 dark:text-white dark:ring-warning-300/20',
                danger: 'bg-error-600 text-white ring-error-700/10 dark:bg-error-500 dark:text-white dark:ring-error-300/20',
                primary: 'bg-brand-600 text-white ring-brand-700/10 dark:bg-brand-500 dark:text-white dark:ring-brand-300/20',
            }[this.normalizeType(type)];
        },
        normalizeAction(action, message) {
            const label = typeof action?.label === 'string' ? action.label.trim() : '';
            const url = typeof action?.url === 'string' ? action.url.trim() : '';

            if (label === '' || !url.startsWith('/') || url.startsWith('//')) {
                return null;
            }

            const index = message.indexOf(label);

            return index === -1
                ? { label, url, before: `${message} `, after: '' }
                : { label, url, before: message.slice(0, index), after: message.slice(index + label.length) };
        },
        titleClass(type) {
            return {
                success: 'text-success-950 dark:text-success-50',
                warning: 'text-warning-950 dark:text-warning-50',
                danger: 'text-error-950 dark:text-error-50',
                primary: 'text-brand-950 dark:text-brand-50',
            }[this.normalizeType(type)];
        },
        messageClass(type) {
            return {
                success: 'text-success-800 dark:text-success-100',
                warning: 'text-warning-800 dark:text-warning-100',
                danger: 'text-error-800 dark:text-error-100',
                primary: 'text-brand-800 dark:text-brand-100',
            }[this.normalizeType(type)];
        },
        closeClass(type) {
            return {
                success: 'text-success-700 hover:bg-success-100 hover:text-success-800 focus:ring-success-200 dark:text-success-100 dark:hover:bg-success-500/20 dark:hover:text-white dark:focus:ring-success-500/30',
                warning: 'text-warning-700 hover:bg-warning-100 hover:text-warning-800 focus:ring-warning-200 dark:text-warning-100 dark:hover:bg-warning-500/20 dark:hover:text-white dark:focus:ring-warning-500/30',
                danger: 'text-error-700 hover:bg-error-100 hover:text-error-800 focus:ring-error-200 dark:text-error-100 dark:hover:bg-error-500/20 dark:hover:text-white dark:focus:ring-error-500/30',
                primary: 'text-brand-700 hover:bg-brand-100 hover:text-brand-800 focus:ring-brand-200 dark:text-brand-100 dark:hover:bg-brand-500/20 dark:hover:text-white dark:focus:ring-brand-500/30',
            }[this.normalizeType(type)];
        },
        progressClass(type) {
            return {
                success: 'bg-success-500 dark:bg-success-400',
                warning: 'bg-warning-500 dark:bg-warning-400',
                danger: 'bg-error-500 dark:bg-error-400',
                primary: 'bg-brand-500 dark:bg-brand-400',
            }[this.normalizeType(type)];
        },
    });
});

window.addEventListener('toast', (event) => {
    const store = window.Alpine?.store?.('toasts');

    if (store) {
        store.push(event.detail || {});
    }
});

const csrfReloadStorageKey = 'edugames:csrf-reload';
const csrfReloadCooldownMs = 15000;

const parseJsonPayload = async (response) => response.json().catch(() => ({}));

const firstPayloadError = (payload) => {
    const errors = payload?.errors;
    if (!errors || typeof errors !== 'object') {
        return null;
    }

    const values = Object.values(errors);
    const first = values.flat?.()?.[0] ?? null;

    if (typeof first === 'string' && first.trim() !== '') {
        return first;
    }

    if (first && typeof first === 'object' && typeof first.message === 'string' && first.message.trim() !== '') {
        return first.message;
    }

    return null;
};

const normalizePayloadErrors = (errors) => {
    if (!errors || typeof errors !== 'object') {
        return {};
    }

    return Object.fromEntries(
        Object.entries(errors).map(([field, messages]) => [
            field,
            (Array.isArray(messages) ? messages : [messages])
                .map((message) => {
                    if (typeof message === 'string') {
                        return message;
                    }

                    if (message && typeof message === 'object' && typeof message.message === 'string') {
                        return message.message;
                    }

                    return '';
                })
                .filter((message) => message.trim() !== ''),
        ]),
    );
};

const imageUploadAllowedMimes = new Set([
    'image/jpeg',
    'image/jpg',
    'image/png',
    'image/webp',
    'image/gif',
    'image/bmp',
    'image/x-ms-bmp',
    'image/tiff',
    'image/avif',
    'image/avif-sequence',
    'image/x-icon',
    'image/vnd.microsoft.icon',
]);
const imageUploadAllowedExtensions = new Set(['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'tiff', 'tif', 'avif', 'ico']);
const imageUploadAccept = '.jpg,.jpeg,.png,.webp,.gif,.bmp,.tiff,.tif,.avif,.ico,image/jpeg,image/png,image/webp,image/gif,image/bmp,image/x-ms-bmp,image/tiff,image/avif,image/avif-sequence,image/x-icon,image/vnd.microsoft.icon';
const imagePreviewBlobCache = new Map();

const imageUploadMaxBytes = (maxKb) => Math.max(1, Number(maxKb || 10240)) * 1024;

const formatUploadBytes = (bytes) => {
    const value = Number(bytes || 0);

    if (value >= 1024 * 1024) {
        return `${(value / 1024 / 1024).toFixed(value % (1024 * 1024) === 0 ? 0 : 1)} MB`;
    }

    return `${Math.ceil(value / 1024)} KB`;
};

const imageUploadExtension = (file) => String(file?.name || '')
    .split('.')
    .pop()
    .toLowerCase();

const imageUploadError = (file, maxKb, labels = {}) => {
    if (!file) {
        return '';
    }

    const maxBytes = imageUploadMaxBytes(maxKb);
    if (Number(file.size || 0) > maxBytes) {
        return String(labels.imageTooLarge || 'Image size must not exceed :max.').replace(':max', formatUploadBytes(maxBytes));
    }

    const mime = String(file.type || '').toLowerCase();
    const extension = imageUploadExtension(file);

    if (mime !== '' && !imageUploadAllowedMimes.has(mime)) {
        return labels.imageInvalidType || 'Allowed image formats: JPG, JPEG, PNG, WebP, GIF, BMP, TIFF, AVIF, ICO.';
    }

    if (extension !== '' && !imageUploadAllowedExtensions.has(extension)) {
        return labels.imageInvalidType || 'Allowed image formats: JPG, JPEG, PNG, WebP, GIF, BMP, TIFF, AVIF, ICO.';
    }

    return '';
};

const revokeObjectUrl = (url) => {
    if (typeof url === 'string' && url.startsWith('blob:') && window.URL?.revokeObjectURL) {
        window.URL.revokeObjectURL(url);
    }
};

const replaceObjectUrl = (target, key, file) => {
    if (!target || !key || !window.URL?.createObjectURL) {
        return '';
    }

    revokeObjectUrl(target[key]);
    const objectUrl = window.URL.createObjectURL(file);
    target[key] = objectUrl;

    return objectUrl;
};

const resolveCachedImagePreviewUrl = async (url) => {
    const originalUrl = String(url || '').trim();

    if (originalUrl === '' || originalUrl.startsWith('blob:') || originalUrl.startsWith('data:')) {
        return originalUrl;
    }

    if (imagePreviewBlobCache.has(originalUrl)) {
        return imagePreviewBlobCache.get(originalUrl);
    }

    if (!window.URL?.createObjectURL || typeof fetch !== 'function') {
        return originalUrl;
    }

    try {
        const parsedUrl = new URL(originalUrl, window.location.origin);
        const sameOrigin = parsedUrl.origin === window.location.origin;
        const response = await fetch(parsedUrl.toString(), {
            credentials: sameOrigin ? 'same-origin' : 'omit',
            headers: {
                Accept: 'image/avif,image/webp,image/png,image/jpeg,image/*,*/*;q=0.8',
            },
        });

        if (!response.ok) {
            return originalUrl;
        }

        const contentType = String(response.headers.get('Content-Type') || '').toLowerCase();
        if (contentType !== '' && !contentType.startsWith('image/')) {
            return originalUrl;
        }

        const objectUrl = window.URL.createObjectURL(await response.blob());
        imagePreviewBlobCache.set(originalUrl, objectUrl);

        return objectUrl;
    } catch (_) {
        return originalUrl;
    }
};

// Media identifiers travel as uuid strings. Builder drafts are retained for 14 days,
// so a draft written before the uuid migration still holds a legacy integer media id.
// Such a value must keep posting under the legacy `*_id` field name, because that is
// the only field the backend's deprecated fallback resolver still accepts for it.
// Draft-compat only: remove once the 14-day draft window has elapsed post-deploy.
const isLegacyMediaId = (value) => /^\d+$/.test(String(value ?? '').trim());

const mediaFieldName = (base, value) => `${base}_${isLegacyMediaId(value) ? 'id' : 'uuid'}`;

const mediaReference = (uuidValue, legacyValue = '') => {
    const uuid = String(uuidValue ?? '').trim();

    return uuid !== '' ? uuid : String(legacyValue ?? '').trim();
};

const temporaryMediaDeleteUrl = (template, mediaId) => {
    const rawTemplate = String(template || '').trim();
    const rawMediaId = String(mediaId || '').trim();

    if (rawTemplate === '' || rawMediaId === '') {
        return '';
    }

    return rawTemplate.replace('__MEDIA__', encodeURIComponent(rawMediaId));
};

const destroyTemporaryMedia = async (template, mediaId, headers = {}) => {
    const deleteUrl = temporaryMediaDeleteUrl(template, mediaId);

    if (deleteUrl === '') {
        return false;
    }

    try {
        const { response } = await requestJsonWithSessionRecovery(deleteUrl, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                ...headers,
            },
        });

        return response.ok;
    } catch (_) {
        return false;
    }
};

window.edugamesImageUploadAccept = imageUploadAccept;
window.edugamesImageUploadError = imageUploadError;
window.edugamesReplaceObjectUrl = replaceObjectUrl;
window.edugamesRevokeObjectUrl = revokeObjectUrl;
window.edugamesResolveCachedImagePreviewUrl = resolveCachedImagePreviewUrl;
window.edugamesTemporaryMediaDeleteUrl = temporaryMediaDeleteUrl;
window.edugamesDestroyTemporaryMedia = destroyTemporaryMedia;

const canAutoReloadForCsrf = () => {
    try {
        const raw = window.sessionStorage?.getItem(csrfReloadStorageKey);
        if (!raw) {
            return true;
        }

        const state = JSON.parse(raw);
        const target = `${window.location.pathname}${window.location.search}`;
        const reloadedRecently = state?.url === target
            && Number.isFinite(Number(state?.at))
            && (Date.now() - Number(state.at)) < csrfReloadCooldownMs;

        return !reloadedRecently;
    } catch (_) {
        return true;
    }
};

const reloadForCsrfMismatch = () => {
    if (!canAutoReloadForCsrf()) {
        return false;
    }

    try {
        window.sessionStorage?.setItem(csrfReloadStorageKey, JSON.stringify({
            url: `${window.location.pathname}${window.location.search}`,
            at: Date.now(),
        }));
    } catch (_) {
        // Ignore storage failures and still attempt a hard refresh.
    }

    window.location.reload();

    return true;
};

const sendJsonRequest = async (url, options = {}) => {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
    });

    noteServerContact();

    const payload = await parseJsonPayload(response);

    return { response, payload, csrfMismatch: !response.ok && isCsrfMismatch(response, payload) };
};

const withCsrfTokenHeader = (options, token) => ({
    ...options,
    headers: { ...(options.headers ?? {}), 'X-CSRF-TOKEN': token },
});

// Callers must branch on csrfMismatch: a dead token is a session problem, and retrying
// it through a plain form navigation strands the browser on the 419 page.
const requestJsonWithSessionRecovery = async (url, options = {}, config = {}) => {
    const mode = config.onCsrfMismatch ?? 'reload';
    const retryable = mode === 'refresh' && options.keepalive !== true;
    const result = retryable
        ? await sendWithCsrfRetry((token) => sendJsonRequest(url, token === '' ? options : withCsrfTokenHeader(options, token)))
        : await sendJsonRequest(url, options);

    if (result.csrfMismatch && mode === 'reload') {
        reloadForCsrfMismatch();
    }

    return result;
};

const submitFormWithFreshCsrfToken = async (form) => {
    // form.submit() bypasses the submit event, so nothing else stops a second click
    // during the await from sending the destructive request twice.
    if (!(form instanceof HTMLFormElement) || form.dataset.csrfSubmitting === '1') {
        return;
    }

    form.dataset.csrfSubmitting = '1';

    const token = await refreshCsrfToken();

    // A refused refresh leaves a token already known to be dead; reloading recovers a
    // live one instead of spending the click on a 419. The reload is loop-guarded, and
    // when it declines the post still goes out and the 419 handler recovers it.
    if (token === '' && reloadForCsrfMismatch()) {
        return;
    }

    form.submit();
};

watchCsrfTokenIdleRefresh();

window.edugamesRefreshCsrfToken = refreshCsrfToken;
window.edugamesSubmitWithFreshCsrfToken = submitFormWithFreshCsrfToken;
window.edugamesRequestJson = requestJsonWithSessionRecovery;
window.edugamesWatchTemporaryImage = watchTemporaryImage;
window.edugamesMoney = { format: formatMoney, minorScale: MINOR_SCALE };
window.edugamesClearPendingSecurityAction = clearPendingSecurityAction;
window.edugamesFirstPayloadError = firstPayloadError;
window.edugamesNormalizePayloadErrors = normalizePayloadErrors;

const recentSearchSharedState = () => {
    if (!window.__edugamesRecentSearchSharedState) {
        window.__edugamesRecentSearchSharedState = {
            itemsByLocale: Object.create(null),
            loadPromisesByLocale: Object.create(null),
        };
    }

    return window.__edugamesRecentSearchSharedState;
};

const recentSearchCacheTtlMs = 5 * 60 * 1000;

const readRecentSearchSessionCache = (key) => {
    if (key === '') {
        return null;
    }

    try {
        const cached = JSON.parse(window.sessionStorage?.getItem(key) || 'null');

        if (!cached || !Array.isArray(cached.items) || Number(cached.expiresAt || 0) <= Date.now()) {
            window.sessionStorage?.removeItem(key);

            return null;
        }

        return cached.items;
    } catch (_) {
        return null;
    }
};

const writeRecentSearchSessionCache = (key, items) => {
    if (key === '') {
        return;
    }

    try {
        window.sessionStorage?.setItem(key, JSON.stringify({
            expiresAt: Date.now() + recentSearchCacheTtlMs,
            items: Array.isArray(items) ? items : [],
        }));
    } catch (_) {
        // Storage availability must not block search.
    }
};

const dispatchRecentSearchSync = (locale, items, cacheKey = '') => {
    const normalizedLocale = String(locale || document.documentElement.lang || 'uz').trim() || 'uz';
    const nextItems = Array.isArray(items) ? [...items] : [];
    const sharedState = recentSearchSharedState();

    sharedState.itemsByLocale[normalizedLocale] = nextItems;
    writeRecentSearchSessionCache(cacheKey, nextItems);

    window.dispatchEvent(new CustomEvent('edugames:recent-searches-updated', {
        detail: {
            locale: normalizedLocale,
            items: nextItems,
        },
    }));
};

window.headerSearchLayer = () => ({
    searchOpen: false,
    searchKept: false,
    searchClosedAt: -Infinity,
    pressBeganInside: false,
    init() {
        ignoreEarlyPresses(
            this.$root.querySelector('.app-header__utility-actions'),
            () => performance.now() - this.searchClosedAt,
        );
    },
    openSearch(event) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();

        if (this.$store.sidebar.isMobileOpen) {
            this.$store.sidebar.setMobileOpen(false);
            window.requestAnimationFrame(() => this.showSearch());
            return;
        }

        this.showSearch();
    },
    showSearch() {
        const pageField = document.getElementById('search-page-q');

        if (pageField) {
            pageField.scrollIntoView({ block: 'center' });
            pageField.focus({ preventScroll: true });
            return;
        }

        this.setSearchLayer(true);
        this.$refs.searchSlot.querySelector('.header-global-search__input').focus({ preventScroll: true });
    },
    closeSearch(reset = false) {
        this.searchKept = false;

        if (!this.searchOpen) {
            if (!reset) {
                this.$root.removeAttribute('data-search-pinned');
            }

            return;
        }

        const search = Alpine.$data(this.$refs.searchSlot.querySelector('.header-global-search'));

        this.setSearchLayer(false);
        this.searchClosedAt = performance.now();

        if (reset) {
            search.query = '';
            search.resetSearchState();
            this.$refs.searchLink.focus({ preventScroll: true });
        }

        search.close();
    },
    closeAfterSearchLink(event) {
        if (event.target.closest('a') && !event.metaKey && !event.ctrlKey && !event.shiftKey) {
            this.closeSearch();
        }
    },
    closeWhenFocusLeavesSearch(event) {
        if (event.relatedTarget && !this.$refs.searchSlot.contains(event.relatedTarget)) {
            this.closeSearch();
        }
    },
    closeFromOutsidePress() {
        if (!this.pressBeganInside) {
            this.closeSearch();
        }
    },
    releaseSearchWhenWide() {
        const wide = window.matchMedia('(min-width: 768px)').matches;

        if (!wide && this.searchKept) {
            this.searchKept = false;
            this.showSearch();
            return;
        }

        if (this.searchOpen !== wide) {
            return;
        }

        this.searchKept = wide;
        this.setSearchLayer(false);
        this.$root.toggleAttribute('data-search-pinned', wide);
    },
    setSearchLayer(open) {
        this.searchOpen = open;
        this.$refs.searchSlot.toggleAttribute('data-open', open);
        this.$root.toggleAttribute('data-search-pinned', open);
    },
});

const LEAST_PANEL_HEIGHT = 200;

window.headerGlobalSearch = (config = {}) => ({
    idBase: typeof config.id === 'string' && config.id.trim() !== '' ? config.id.trim() : 'global-search',
    query: '',
    results: [],
    total: 0,
    popularSuggestions: Array.isArray(config.suggestions) ? config.suggestions : [],
    recentSearches: [],
    loading: false,
    error: '',
    controller: null,
    isFocused: false,
    dismissed: false,
    activeIndex: -1,
    hasSearched: false,
    searchTimer: null,
    panelStyle: {},
    requestSequence: 0,
    activeRequestId: 0,
    inFlightRequestKey: '',
    cache: Object.create(null),
    minQueryLength: Math.max(2, Number(config.minQueryLength || 2)),
    debounceMs: Math.max(150, Number(config.debounceMs || 300)),
    cacheTtlMs: Math.max(1000, Number(config.cacheTtlMs || 30000)),
    recentSearchLimit: Math.max(1, Number(config.recentSearchLimit || 5)),
    canPersistRecentSearches: config.canPersistRecentSearches === true,
    historyEndpoint: typeof config.historyEndpoint === 'string' ? config.historyEndpoint.trim() : '',
    historyStoreUrl: typeof config.historyStoreUrl === 'string' ? config.historyStoreUrl.trim() : '',
    historyDeleteUrl: typeof config.historyDeleteUrl === 'string' ? config.historyDeleteUrl.trim() : '',
    historyCacheNamespace: typeof config.historyCacheNamespace === 'string' ? config.historyCacheNamespace.trim() : '',
    historySyncHandler: null,
    viewportHandler: null,
    init() {
        this.viewportHandler = () => this.syncPanelPosition();
        window.visualViewport?.addEventListener('resize', this.viewportHandler);
        window.visualViewport?.addEventListener('scroll', this.viewportHandler);

        if (this.canPersistRecentSearches) {
            this.historySyncHandler = (event) => {
                if (String(event?.detail?.locale || '') !== this.localeValue()) {
                    return;
                }

                this.recentSearches = this.normalizeRecentSearches(event.detail.items);
            };

            window.addEventListener('edugames:recent-searches-updated', this.historySyncHandler);
            void this.loadRecentSearches();
        }

        this.$nextTick(() => this.syncPanelPosition());
    },
    destroy() {
        window.visualViewport?.removeEventListener('resize', this.viewportHandler);
        window.visualViewport?.removeEventListener('scroll', this.viewportHandler);

        if (this.historySyncHandler) {
            window.removeEventListener('edugames:recent-searches-updated', this.historySyncHandler);
        }
    },
    get normalizedQuery() {
        return this.normalizeQuery(this.query);
    },
    get hasInputText() {
        return String(this.query ?? '') !== '';
    },
    get hasQuery() {
        return this.normalizedQuery !== '';
    },
    get hasSearchableQuery() {
        return this.normalizedQuery.length >= this.minQueryLength;
    },
    get helperTextId() {
        return `${this.idBase}-hint`;
    },
    get listboxId() {
        return `${this.idBase}-listbox`;
    },
    get showHelperText() {
        return this.isFocused && this.hasQuery && !this.hasSearchableQuery;
    },
    get recentSuggestionItems() {
        return this.recentSearches.map((query) => ({
            query,
            title: query,
            url: this.buildSearchPath(query),
        }));
    },
    get popularSuggestionItems() {
        const seenUrls = new Set(this.recentSuggestionItems.map((item) => item.url));

        return this.popularSuggestions
            .filter((item) => {
                const title = typeof item?.title === 'string' ? item.title.trim() : '';
                const url = typeof item?.url === 'string' ? item.url.trim() : '';

                return title !== '' && url !== '' && !seenUrls.has(url);
            })
            .slice(0, this.recentSearchLimit)
            .map((item) => ({
                title: String(item.title).trim(),
                url: String(item.url).trim(),
            }));
    },
    get suggestionItems() {
        return [
            ...this.recentSuggestionItems,
            ...this.popularSuggestionItems,
        ];
    },
    get panelState() {
        if (!this.isFocused || this.dismissed) {
            return 'closed';
        }

        if (this.hasSearchableQuery) {
            if (this.loading) {
                return 'loading';
            }

            if (this.error !== '') {
                return 'error';
            }

            if (this.results.length > 0) {
                return 'results';
            }

            if (this.hasSearched) {
                return 'empty';
            }

            return 'closed';
        }

        if (!this.hasQuery && this.suggestionItems.length > 0) {
            return 'suggestions';
        }

        return 'closed';
    },
    get isPanelOpen() {
        return this.panelState !== 'closed';
    },
    get navigableItems() {
        return this.panelState === 'results'
            ? this.results
            : (this.panelState === 'suggestions' ? this.suggestionItems : []);
    },
    get activeDescendant() {
        return this.activeIndex >= 0 && this.activeIndex < this.navigableItems.length
            ? this.optionId(this.activeIndex)
            : null;
    },
    normalizeQuery(value) {
        return String(value ?? '')
            .replace(/\s+/g, ' ')
            .trim()
            .slice(0, 100);
    },
    buildSearchPath(query) {
        const url = new URL(config.searchUrl || '/search', window.location.origin);
        url.searchParams.set('q', query);

        return url.pathname + url.search;
    },
    requestKey(query) {
        return [
            String(config.locale || document.documentElement.lang || 'uz'),
            String(config.limit || 8),
            query.toLocaleLowerCase(),
        ].join('|');
    },
    optionId(index) {
        return `${this.idBase}-option-${index}`;
    },
    isDesktopViewport() {
        return typeof window !== 'undefined' && window.matchMedia('(min-width: 1280px)').matches;
    },
    resolvePanelInset() {
        if (typeof window === 'undefined' || typeof document === 'undefined') {
            return 16;
        }

        const rootStyles = window.getComputedStyle(document.documentElement);
        const configuredGap = Number.parseFloat(rootStyles.getPropertyValue('--app-shell-gap-x'));

        return Math.max(
            12,
            Math.round(Number.isFinite(configuredGap) && configuredGap > 0 ? configuredGap : 16),
        );
    },
    roomBelowInput() {
        const viewport = window.visualViewport;
        const visibleBottom = viewport ? viewport.offsetTop + viewport.height : window.innerHeight;
        const bars = [...document.querySelectorAll('.mobile-bottom-nav, #cookieConsentBanner')]
            .filter((bar) => getComputedStyle(bar).visibility !== 'hidden')
            .map((bar) => bar.getBoundingClientRect())
            .filter((box) => box.height > 0)
            .map((box) => box.top);

        return Math.round(Math.min(visibleBottom, ...bars) - this.$refs.input.getBoundingClientRect().bottom - 16);
    },
    makeRoom() {
        if (!config.fitsPage) {
            return;
        }

        if (this.roomBelowInput() < LEAST_PANEL_HEIGHT) {
            this.$root.scrollIntoView({ block: 'start' });
        }

        this.syncPanelPosition();
    },
    syncPanelPosition() {
        if (typeof window === 'undefined') {
            return;
        }

        if (config.fitsPage) {
            if (this.$refs?.input) {
                this.panelStyle = {
                    '--header-search-panel-max-height': `${Math.max(this.roomBelowInput(), LEAST_PANEL_HEIGHT)}px`,
                };
            }

            return;
        }

        if (this.isDesktopViewport()) {
            this.panelStyle = {};
            return;
        }

        const input = this.$refs?.input;

        if (!input) {
            return;
        }

        const rect = input.getBoundingClientRect();
        const inset = this.resolvePanelInset();
        const top = Math.max(Math.round(rect.bottom + 8), 0);
        const viewport = window.visualViewport;
        const visibleBottom = viewport ? viewport.offsetTop + viewport.height : window.innerHeight;

        this.panelStyle = {
            '--header-search-panel-max-height': `${Math.max(Math.round(visibleBottom - top - 8), 96)}px`,
            '--header-search-panel-top': `${top}px`,
            '--header-search-panel-inline-start': `${inset}px`,
            '--header-search-panel-inline-end': `${inset}px`,
        };
    },
    isActiveIndex(index) {
        return this.activeIndex === index;
    },
    recentOptionIndex(index) {
        return index;
    },
    popularOptionIndex(index) {
        return this.recentSuggestionItems.length + index;
    },
    setActiveIndex(index) {
        if (index >= 0 && index < this.navigableItems.length) {
            this.activeIndex = index;
        }
    },
    normalizeRecentSearches(items) {
        return Array.isArray(items)
            ? items
                .map((item) => this.normalizeQuery(item))
                .filter((item) => item.length >= this.minQueryLength)
                .slice(0, this.recentSearchLimit)
            : [];
    },
    localeValue() {
        return String(config.locale || document.documentElement.lang || 'uz');
    },
    historyCacheKey() {
        if (this.historyCacheNamespace === '') {
            return '';
        }

        return `edugames:recent-searches:v1:${this.historyCacheNamespace}:${this.localeValue()}`;
    },
    csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    },
    historyHeaders(contentType = null) {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };

        const csrfToken = this.csrfToken();

        if (csrfToken !== '') {
            headers['X-CSRF-TOKEN'] = csrfToken;
        }

        if (typeof contentType === 'string' && contentType !== '') {
            headers['Content-Type'] = contentType;
        }

        return headers;
    },
    historyUrl(baseUrl, query = null) {
        const url = new URL(baseUrl, window.location.origin);
        url.searchParams.set('locale', this.localeValue());

        if (typeof query === 'string' && query !== '') {
            url.searchParams.set('query', query);
        }

        return url.toString();
    },
    async loadRecentSearches() {
        if (!this.canPersistRecentSearches || this.historyEndpoint === '') {
            this.recentSearches = [];
            return;
        }

        const locale = this.localeValue();
        const sharedState = recentSearchSharedState();
        const cachedItems = sharedState.itemsByLocale[locale];

        if (Array.isArray(cachedItems)) {
            this.recentSearches = this.normalizeRecentSearches(cachedItems);
            return;
        }

        const sessionCachedItems = readRecentSearchSessionCache(this.historyCacheKey());

        if (Array.isArray(sessionCachedItems)) {
            this.recentSearches = this.normalizeRecentSearches(sessionCachedItems);
            dispatchRecentSearchSync(locale, this.recentSearches, this.historyCacheKey());

            return;
        }

        if (!sharedState.loadPromisesByLocale[locale]) {
            sharedState.loadPromisesByLocale[locale] = (async () => {
                try {
                    const { response, payload } = await requestJsonWithSessionRecovery(this.historyUrl(this.historyEndpoint), {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: this.historyHeaders(),
                    });

                    if (!response.ok) {
                        throw new Error('recent_search_load_failed');
                    }

                    return this.normalizeRecentSearches(payload?.data);
                } catch (_) {
                    return null;
                }
            })()
                .then((items) => {
                    if (items === null) {
                        return [];
                    }

                    dispatchRecentSearchSync(locale, items, this.historyCacheKey());

                    return items;
                })
                .finally(() => {
                    delete sharedState.loadPromisesByLocale[locale];
                });
        }

        this.recentSearches = this.normalizeRecentSearches(await sharedState.loadPromisesByLocale[locale]);
    },
    async persistRecentSearch(query) {
        if (!this.canPersistRecentSearches || this.historyStoreUrl === '') {
            return;
        }

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.historyStoreUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: this.historyHeaders('application/json'),
                body: JSON.stringify({
                    query,
                    locale: this.localeValue(),
                }),
            });

            if (!response.ok) {
                throw new Error('recent_search_store_failed');
            }

            this.recentSearches = this.normalizeRecentSearches(payload?.data);
            dispatchRecentSearchSync(this.localeValue(), this.recentSearches, this.historyCacheKey());
        } catch (_) {
            // Recent-search persistence should not block navigation.
        }
    },
    async deleteRecentSearch(query) {
        if (!this.canPersistRecentSearches || this.historyDeleteUrl === '') {
            return;
        }

        const { response, payload } = await requestJsonWithSessionRecovery(this.historyUrl(this.historyDeleteUrl, query), {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: this.historyHeaders(),
        });

        if (!response.ok) {
            throw new Error('recent_search_delete_failed');
        }

        this.recentSearches = this.normalizeRecentSearches(payload?.data);
        dispatchRecentSearchSync(this.localeValue(), this.recentSearches, this.historyCacheKey());
    },
    rememberRecentSearch(query) {
        if (!this.canPersistRecentSearches) {
            return;
        }

        const normalized = this.normalizeQuery(query);

        if (normalized.length < this.minQueryLength) {
            return;
        }

        this.recentSearches = [
            normalized,
            ...this.recentSearches.filter((item) => item.toLocaleLowerCase() !== normalized.toLocaleLowerCase()),
        ].slice(0, this.recentSearchLimit);
        dispatchRecentSearchSync(this.localeValue(), this.recentSearches, this.historyCacheKey());

        void this.persistRecentSearch(normalized);
    },
    async removeRecentSearch(query) {
        const normalized = this.normalizeQuery(query);

        if (normalized === '') {
            return;
        }

        const previousRecentSearches = [...this.recentSearches];
        const nextRecentSearches = this.recentSearches.filter((item) => item.toLocaleLowerCase() !== normalized.toLocaleLowerCase());

        if (nextRecentSearches.length === this.recentSearches.length) {
            return;
        }

        this.$refs.input?.focus();
        this.dismissed = false;
        this.isFocused = true;
        this.recentSearches = nextRecentSearches;
        dispatchRecentSearchSync(this.localeValue(), this.recentSearches, this.historyCacheKey());

        try {
            await this.deleteRecentSearch(normalized);
        } catch (_) {
            this.recentSearches = previousRecentSearches;
            dispatchRecentSearchSync(this.localeValue(), this.recentSearches, this.historyCacheKey());
        }

        if (this.activeIndex >= this.navigableItems.length) {
            this.activeIndex = this.navigableItems.length - 1;
        }

        this.$nextTick(() => this.syncPanelPosition());
    },
    getCachedResult(key) {
        const cached = this.cache[key];

        if (!cached) {
            return null;
        }

        if ((Date.now() - cached.cachedAt) > this.cacheTtlMs) {
            delete this.cache[key];

            return null;
        }

        return cached.payload;
    },
    cacheResult(key, payload) {
        this.cache[key] = {
            payload,
            cachedAt: Date.now(),
        };
    },
    abortActiveRequest() {
        this.controller?.abort?.();
        this.controller = null;
        this.inFlightRequestKey = '';
    },
    resetSearchState() {
        window.clearTimeout(this.searchTimer);
        this.abortActiveRequest();
        this.results = [];
        this.error = '';
        this.loading = false;
        this.hasSearched = false;
        this.activeIndex = -1;
    },
    handleFocusIn() {
        this.isFocused = true;
        this.dismissed = false;
        this.$nextTick(() => this.syncPanelPosition());

        if (this.hasSearchableQuery && this.results.length === 0 && !this.loading && !this.hasSearched) {
            this.scheduleSearch({ immediate: true });
        }
    },
    close() {
        this.isFocused = false;
        this.dismissed = false;
        this.activeIndex = -1;
    },
    isInOpenPhoneLayer() {
        return this.$root.closest('[data-open]') !== null;
    },
    closeFromOutside(event) {
        if (!this.isInOpenPhoneLayer() && !event.target.closest('.app-header__search-link')) {
            this.close();
        }
    },
    handleFocusOut(event) {
        const nextFocusedElement = event.relatedTarget;

        if (this.isInOpenPhoneLayer()) {
            return;
        }

        if (nextFocusedElement && this.$root.contains(nextFocusedElement)) {
            return;
        }

        window.setTimeout(() => {
            if (!this.$root.contains(document.activeElement)) {
                this.close();
            }
        }, 0);
    },
    dismissPanel() {
        this.dismissed = true;
        this.activeIndex = -1;
    },
    handleInput() {
        this.makeRoom();
        this.dismissed = false;
        this.activeIndex = -1;
        this.error = '';

        if (!this.hasSearchableQuery) {
            this.resetSearchState();
            return;
        }

        this.scheduleSearch();
    },
    scheduleSearch(options = {}) {
        const { immediate = false, force = false } = options;
        const query = this.normalizedQuery;

        window.clearTimeout(this.searchTimer);

        if (query.length < this.minQueryLength) {
            this.resetSearchState();
            return;
        }

        const requestKey = this.requestKey(query);

        if (this.inFlightRequestKey !== '' && this.inFlightRequestKey !== requestKey) {
            this.abortActiveRequest();
        }

        const cachedPayload = force ? null : this.getCachedResult(requestKey);

        if (cachedPayload !== null) {
            this.applyPayload(cachedPayload);
            return;
        }

        if (!force && this.loading && this.inFlightRequestKey === requestKey) {
            return;
        }

        this.results = [];
        this.error = '';
        this.hasSearched = false;
        this.loading = true;

        if (immediate) {
            void this.search(query, requestKey, force);

            return;
        }

        this.searchTimer = window.setTimeout(() => {
            void this.search(query, requestKey, force);
        }, this.debounceMs);
    },
    applyPayload(payload) {
        this.results = Array.isArray(payload?.results) ? payload.results : [];
        this.total = Number(payload?.total ?? 0);

        if (Array.isArray(payload?.suggestions) && payload.suggestions.length > 0) {
            this.popularSuggestions = payload.suggestions;
        }

        this.error = '';
        this.loading = false;
        this.hasSearched = true;
        this.activeIndex = -1;
    },
    async search(expectedQuery = this.normalizedQuery, expectedRequestKey = this.requestKey(expectedQuery), force = false) {
        if (!force && (this.normalizedQuery !== expectedQuery || expectedQuery.length < this.minQueryLength)) {
            this.loading = false;
            return;
        }

        const cachedPayload = force ? null : this.getCachedResult(expectedRequestKey);

        if (cachedPayload !== null) {
            this.applyPayload(cachedPayload);
            return;
        }

        this.abortActiveRequest();

        const controller = new AbortController();
        const requestId = ++this.requestSequence;

        this.controller = controller;
        this.activeRequestId = requestId;
        this.inFlightRequestKey = expectedRequestKey;
        this.loading = true;

        let failureMessage = config.errorMessage || '';

        try {
            const url = new URL(config.endpoint || '/api/search', window.location.origin);
            url.searchParams.set('q', expectedQuery);
            url.searchParams.set('type', 'all');
            url.searchParams.set('locale', config.locale || document.documentElement.lang || 'uz');
            url.searchParams.set('limit', String(config.limit || 8));
            url.searchParams.set('layout', 'flat');

            const response = await fetch(url, {
                credentials: 'same-origin',
                signal: this.controller.signal,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
            });

            if (!response.ok) {
                if (response.status === 429) {
                    failureMessage = config.tooManyMessage || failureMessage;
                }

                throw new Error('search_failed');
            }

            const payload = await response.json();

            if (requestId !== this.activeRequestId || this.requestKey(this.normalizedQuery) !== expectedRequestKey) {
                return;
            }

            this.cacheResult(expectedRequestKey, payload);
            this.applyPayload(payload);
        } catch (error) {
            if (error?.name === 'AbortError' || requestId !== this.activeRequestId) {
                return;
            }

            if (this.requestKey(this.normalizedQuery) !== expectedRequestKey) {
                return;
            }

            this.results = [];
            this.error = failureMessage;
            this.loading = false;
            this.hasSearched = true;
        } finally {
            if (requestId === this.activeRequestId && this.inFlightRequestKey === expectedRequestKey) {
                this.loading = false;
                this.controller = null;
                this.inFlightRequestKey = '';
            }
        }
    },
    selectResult(result) {
        const url = typeof result?.url === 'string' ? result.url : '';

        if (url === '') {
            return;
        }

        this.rememberRecentSearch(this.normalizedQuery);
        window.location.assign(url);
    },
    selectSuggestion(suggestion) {
        const url = typeof suggestion?.url === 'string' ? suggestion.url : '';

        if (url === '') {
            return;
        }

        window.location.assign(url);
    },
    selectActiveItem() {
        const item = this.navigableItems[this.activeIndex];

        if (!item) {
            return;
        }

        if (this.panelState === 'results') {
            this.selectResult(item);
            return;
        }

        this.selectSuggestion(item);
    },
    clear() {
        this.query = '';
        this.dismissed = false;
        this.resetSearchState();
        this.$nextTick(() => {
            this.$refs.input?.focus();
            this.syncPanelPosition();
        });
    },
    fillQuery(text) {
        // Insert a suggestion into the input WITHOUT submitting/navigating,
        // like Google's ↖ affordance. Keeps the panel open and refreshes the
        // live results for the inserted term.
        this.$refs.input?.focus();
        this.query = typeof text === 'string' ? text : '';
        this.dismissed = false;
        this.$nextTick(() => this.syncPanelPosition());
        this.scheduleSearch();
    },
    retry() {
        if (!this.hasSearchableQuery) {
            return;
        }

        this.$refs.input?.focus();
        this.scheduleSearch({ immediate: true, force: true });
    },
    handleKeydown(event) {
        switch (event.key) {
            case 'ArrowDown':
                if (!this.isPanelOpen || this.navigableItems.length === 0) {
                    return;
                }

                event.preventDefault();
                this.activeIndex = this.activeIndex < (this.navigableItems.length - 1)
                    ? this.activeIndex + 1
                    : 0;
                break;

            case 'ArrowUp':
                if (!this.isPanelOpen || this.navigableItems.length === 0) {
                    return;
                }

                event.preventDefault();
                this.activeIndex = this.activeIndex > 0
                    ? this.activeIndex - 1
                    : this.navigableItems.length - 1;
                break;

            case 'Enter':
                if (this.isPanelOpen && this.activeIndex >= 0) {
                    event.preventDefault();
                    this.selectActiveItem();
                    return;
                }

                if (this.hasSearchableQuery) {
                    event.preventDefault();
                    this.submit();
                }
                break;

            case 'Escape':
                if (this.isPanelOpen || this.showHelperText) {
                    event.preventDefault();
                    this.dismissPanel();
                }
                break;

            default:
                break;
        }
    },
    submit() {
        const query = this.normalizedQuery;

        if (query.length < this.minQueryLength) {
            this.isFocused = true;
            this.dismissed = false;
            return;
        }

        window.location.assign(this.buildSearchPath(query));
    },
});

const avatarUrlNeedsRefresh = (value) => {
    if (typeof value !== 'string' || value === '') {
        return false;
    }

    try {
        const url = new URL(value, window.location.origin);
        const expires = Number(url.searchParams.get('expires') ?? 0);

        return Number.isFinite(expires) && expires > 0 && Date.now() >= ((expires * 1000) - avatarRefreshLeadTimeMs);
    } catch (_) {
        return false;
    }
};

const fetchAvatarUrl = async (refreshUrl) => {
    if (typeof refreshUrl !== 'string' || refreshUrl === '') {
        return null;
    }

    const response = await fetch(refreshUrl, {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
        },
    });

    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        return null;
    }

    const avatarUrl = payload.data?.avatar?.url || payload.data?.avatarUrl;

    return typeof avatarUrl === 'string' && avatarUrl !== '' ? avatarUrl : null;
};

const deleteNotificationByUrl = async (deleteUrl) => {
    const { response, payload } = await requestJsonWithSessionRecovery(deleteUrl, {
        method: 'DELETE',
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
    });

    if (!response.ok) {
        throw new Error(payload.message || 'Notification delete failed');
    }

    return payload;
};

window.deleteNotificationByUrl = deleteNotificationByUrl;

const publishNotificationDeleted = (uuid, payload = {}) => {
    window.dispatchEvent(new CustomEvent('notifications:deleted', {
        detail: {
            ...payload,
            notificationUuid: uuid,
        },
    }));
};

const notificationSenderIconClass = (notification) => {
    const kind = notification?.senderKind ?? 'system';

    if (kind === 'user') {
        return 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/[0.04] dark:text-gray-300 dark:ring-gray-700';
    }

    if (kind === 'admin') {
        return 'bg-indigo-50 text-indigo-600 ring-indigo-100 dark:bg-indigo-500/10 dark:text-indigo-300 dark:ring-indigo-500/20';
    }

    if (kind === 'operator') {
        return 'bg-emerald-50 text-emerald-600 ring-emerald-100 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/20';
    }

    if (notification?.type === 'success') {
        return 'bg-emerald-50 text-emerald-600 ring-emerald-100 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/20';
    }

    if (notification?.type === 'warning') {
        return 'bg-orange-50 text-orange-600 ring-orange-100 dark:bg-orange-500/10 dark:text-orange-300 dark:ring-orange-500/20';
    }

    if (notification?.type === 'error') {
        return 'bg-red-50 text-red-600 ring-red-100 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/20';
    }

    return 'bg-sky-50 text-sky-600 ring-sky-100 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-500/20';
};

const isEditableShortcutTarget = (target) => {
    if (!(target instanceof HTMLElement)) {
        return false;
    }

    return Boolean(target.closest('input, textarea, select, [contenteditable="true"], [contenteditable=""]'));
};

window.keyboardShortcuts = (config = {}) => ({
    open: false,
    returnFocusElement: null,
    pendingPrefix: '',
    pendingTimer: null,
    items: Array.isArray(config.items) ? config.items : [],
    labels: {
        title: config.labels?.title ?? '',
        subtitle: config.labels?.subtitle ?? '',
        navigation: config.labels?.navigation ?? '',
        help: config.labels?.help ?? '',
        escape: config.labels?.escape ?? '',
        close: config.labels?.close ?? '',
    },
    handleKeydown(event) {
        if (event.key === 'Escape') {
            this.clearPending();

            if (this.open) {
                event.preventDefault();
                this.close();
            }

            window.dispatchEvent(new CustomEvent('app:close-modal'));

            return;
        }

        if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || isEditableShortcutTarget(event.target)) {
            return;
        }

        if (event.key === '?' || (event.key === '/' && event.shiftKey)) {
            event.preventDefault();
            this.show();
            return;
        }

        const key = String(event.key || '').toLowerCase();

        if (key === 'g') {
            event.preventDefault();
            this.setPending('g');
            return;
        }

        if (this.pendingPrefix === 'g') {
            const item = this.items.find((candidate) => Array.isArray(candidate.keys) && candidate.keys.join(' ') === `g ${key}`);

            this.clearPending();

            if (item) {
                event.preventDefault();
                this.go(item);
            }
        }
    },
    show() {
        if (this.open) {
            return;
        }

        this.returnFocusElement = document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
        this.open = true;
        acquireUiModalBodyLock();
        this.$nextTick(() => {
            this.$refs.closeButton?.focus();
        });
    },
    close() {
        if (!this.open) {
            return;
        }

        this.open = false;
        releaseUiModalBodyLock();

        const returnFocusElement = this.returnFocusElement;
        this.returnFocusElement = null;

        if (returnFocusElement instanceof HTMLElement && document.contains(returnFocusElement)) {
            this.$nextTick(() => returnFocusElement.focus({ preventScroll: true }));
        }
    },
    go(item) {
        const href = typeof item?.href === 'string' ? item.href : '';

        if (href === '') {
            return;
        }

        window.location.assign(href);
    },
    setPending(value) {
        this.clearPending();
        this.pendingPrefix = value;
        this.pendingTimer = window.setTimeout(() => this.clearPending(), 1200);
    },
    clearPending() {
        if (this.pendingTimer) {
            window.clearTimeout(this.pendingTimer);
        }

        this.pendingPrefix = '';
        this.pendingTimer = null;
    },
    trapFocus(event) {
        if (!this.open || !this.$refs.dialog) {
            return;
        }

        const focusable = focusableElementsWithin(this.$refs.dialog);

        if (focusable.length === 0) {
            event.preventDefault();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
            return;
        }

        if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    },
    destroy() {
        if (this.open) {
            this.open = false;
            releaseUiModalBodyLock();
        }
    },
});

const browserPushBase64ToUint8Array = (value) => {
    const normalized = String(value || '').trim();

    if (normalized === '') {
        return new Uint8Array();
    }

    const padding = '='.repeat((4 - (normalized.length % 4)) % 4);
    const base64 = (normalized + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = window.atob(base64);

    return Uint8Array.from(raw, (char) => char.charCodeAt(0));
};

window.notificationDropdown = (config = {}) => ({
    dropdownOpen: false,
    panelStyle: '',
    notifications: Array.isArray(config.notifications) ? config.notifications : [],
    unreadCount: Number(config.unreadCount ?? 0),
    deletingNotificationUuids: [],
    markingAllRead: false,
    deleteConfirmOpen: false,
    deleteConfirmSubmitting: false,
    pendingDeleteNotification: null,
    pendingDeleteEvent: null,
    channelName: typeof config.channelName === 'string' ? config.channelName : '',
    audioUrl: typeof config.audioUrl === 'string' ? config.audioUrl : '',
    currentDeviceId: Number(config.currentDeviceId ?? 0),
    maxItems: Number(config.maxItems ?? 5),
    notificationAudio: null,
    echoChannel: null,
    browserPush: {
        serverEnabled: Boolean(config.browserPush?.serverEnabled),
        publicKey: typeof config.browserPush?.publicKey === 'string' ? config.browserPush.publicKey : '',
        subscribeUrl: typeof config.browserPush?.subscribeUrl === 'string' ? config.browserPush.subscribeUrl : '',
        unsubscribeUrl: typeof config.browserPush?.unsubscribeUrl === 'string' ? config.browserPush.unsubscribeUrl : '',
        labels: typeof config.browserPush?.labels === 'object' && config.browserPush?.labels
            ? config.browserPush.labels
            : {},
    },
    browserPushSupported: false,
    browserPushBusy: false,
    browserPushPermission: 'default',
    browserPushSubscribed: false,
    browserPushEndpoint: '',
    labels: {
        emptyTitle: config.emptyTitle ?? '',
        emptyText: config.emptyText ?? '',
        emptyMessage: config.emptyMessage ?? '',
    },
    init() {
        this.notifications = this.notifications.map((notification) => this.normalizeNotification(notification));
        this.refreshExpiredNotificationAvatars();
        this.connectRealtime();
        this.bootstrapBrowserPush();
        window.addEventListener('notifications:deleted', (event) => this.applyExternalDeletion(event.detail));
    },
    toggleDropdown() {
        this.dropdownOpen = !this.dropdownOpen;

        if (this.dropdownOpen) {
            this.$nextTick(() => this.updatePosition());
        }
    },
    closeDropdown() {
        this.dropdownOpen = false;
    },
    repositionIfOpen() {
        if (!this.dropdownOpen) {
            return;
        }

        this.$nextTick(() => this.updatePosition());
    },
    updatePosition() {
        const trigger = this.$refs.trigger;
        const panel = this.$refs.panel;

        if (!trigger || !panel) {
            return;
        }

        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        const viewportPadding = 12;
        const gap = 12;
        const triggerRect = trigger.getBoundingClientRect();
        const panelRect = panel.getBoundingClientRect();
        const panelWidth = Math.min(
            panelRect.width || Math.min(480, viewportWidth - (viewportPadding * 2)),
            viewportWidth - (viewportPadding * 2)
        );
        const preferredLeft = triggerRect.right - panelWidth;
        const minLeft = viewportPadding;
        const maxLeft = Math.max(viewportPadding, viewportWidth - panelWidth - viewportPadding);
        const left = Math.min(Math.max(preferredLeft, minLeft), maxLeft);
        const spaceBelow = viewportHeight - triggerRect.bottom - gap - viewportPadding;
        const spaceAbove = triggerRect.top - gap - viewportPadding;
        const openAbove = spaceBelow < Math.min(panelRect.height, 320) && spaceAbove > spaceBelow;
        const top = openAbove
            ? Math.max(viewportPadding, triggerRect.top - gap - Math.min(panelRect.height, viewportHeight - (viewportPadding * 2)))
            : triggerRect.bottom + gap;
        const maxHeight = Math.max(180, openAbove ? spaceAbove : spaceBelow);

        this.panelStyle = `left:${left}px;top:${top}px;max-height:${maxHeight}px;`;
    },
    async connectRealtime() {
        if (!this.channelName || this.echoChannel) {
            return;
        }

        const echo = window.Echo || (typeof window.ensureEcho === 'function' ? await window.ensureEcho() : null);

        if (!echo || this.echoChannel || !this.channelName) {
            return;
        }

        this.echoChannel = echo.private(this.channelName);
        this.echoChannel.listen('.notifications.updated', (payload) => this.applyRealtimeUpdate(payload));
    },
    applyRealtimeUpdate(payload) {
        if (!payload || typeof payload !== 'object') {
            return;
        }

        if (payload.sessionTargeted === true || Number(payload.excludedDeviceId ?? 0) > 0) {
            if (this.currentDeviceId <= 0) {
                return;
            }

            const targetDeviceIds = Array.isArray(payload.targetDeviceIds)
                ? payload.targetDeviceIds.map((deviceId) => Number(deviceId))
                : [];

            if (
                Number(payload.excludedDeviceId) === this.currentDeviceId
                || (targetDeviceIds.length > 0 && !targetDeviceIds.includes(this.currentDeviceId))
                || targetDeviceIds.length === 0
            ) {
                return;
            }
        }

        const suppressedSupportNotification = payload.action === 'created'
            && payload.notification
            && this.shouldSuppressNotification(payload.notification);

        if (payload.action === 'created' && payload.notification) {
            if (!suppressedSupportNotification) {
                this.prependNotification(payload.notification);
                this.playNotificationSound();
            }
        }

        if (payload.action === 'read' && typeof payload.notificationUuid === 'string') {
            this.markNotificationAsRead(payload.notificationUuid);
        }

        if (payload.action === 'read_all') {
            this.markManyNotificationsAsRead(Array.isArray(payload.notificationUuids) ? payload.notificationUuids : []);
        }

        if (payload.action === 'deleted' && typeof payload.notificationUuid === 'string') {
            this.removeNotification(payload.notificationUuid);
        }

        const deviceCounts = payload.countsByDeviceId?.[String(this.currentDeviceId)] ?? null;
        const nextUnreadCount = typeof deviceCounts?.unreadCount === 'number'
            ? deviceCounts.unreadCount
            : payload.unreadCount;

        if (typeof nextUnreadCount === 'number' && !suppressedSupportNotification) {
            this.unreadCount = nextUnreadCount;
        }

        if (this.dropdownOpen) {
            this.$nextTick(() => this.updatePosition());
        }

        window.dispatchEvent(new CustomEvent('notifications:updated', { detail: payload }));
    },
    applyExternalDeletion(payload) {
        if (!payload || typeof payload !== 'object') {
            return;
        }

        if (typeof payload.notificationUuid === 'string') {
            this.removeNotification(payload.notificationUuid);
        }

        if (typeof payload.unreadCount === 'number') {
            this.unreadCount = payload.unreadCount;
        }
    },
    prependNotification(notification) {
        const nextNotification = this.normalizeNotification(notification);

        this.notifications = [
            nextNotification,
            ...this.notifications.filter((item) => item.uuid !== nextNotification.uuid),
        ].slice(0, this.maxItems);
    },
    markNotificationAsRead(uuid) {
        this.notifications = this.notifications.map((notification) => (
            notification.uuid === uuid ? { ...notification, isRead: true } : notification
        ));
    },
    markManyNotificationsAsRead(notificationUuids) {
        if (notificationUuids.length === 0) {
            this.notifications = this.notifications.map((notification) => ({ ...notification, isRead: true }));
            return;
        }

        const uuidSet = new Set(notificationUuids);
        this.notifications = this.notifications.map((notification) => (
            uuidSet.has(notification.uuid) ? { ...notification, isRead: true } : notification
        ));
    },
    async markAllRead(event = null) {
        const form = event?.target instanceof HTMLFormElement ? event.target : null;
        const url = form?.action || '';

        if (!url || this.markingAllRead) {
            return;
        }

        this.markingAllRead = true;

        try {
            const { response, payload, csrfMismatch } = await requestJsonWithSessionRecovery(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
            });

            if (csrfMismatch) {
                return;
            }

            if (!response.ok) {
                throw new Error(payload.message || 'Mark all read failed');
            }

            this.markManyNotificationsAsRead([]);
            this.unreadCount = Number(payload.unreadCount ?? 0);
        } catch (_) {
            if (form) {
                form.submit();
            }
        } finally {
            this.markingAllRead = false;
        }
    },
    requestDeleteNotification(notification, event = null) {
        if (!notification || typeof notification !== 'object') {
            return;
        }

        this.pendingDeleteNotification = notification;
        this.pendingDeleteEvent = event;
        this.deleteConfirmOpen = true;
    },
    cancelDeleteNotification() {
        if (this.deleteConfirmSubmitting) {
            return;
        }

        this.deleteConfirmOpen = false;
        this.pendingDeleteNotification = null;
        this.pendingDeleteEvent = null;
    },
    async confirmDeleteNotification() {
        if (!this.pendingDeleteNotification || this.deleteConfirmSubmitting) {
            return;
        }

        this.deleteConfirmSubmitting = true;

        try {
            const deleted = await this.deleteNotification(this.pendingDeleteNotification, this.pendingDeleteEvent);

            if (deleted) {
                this.deleteConfirmOpen = false;
                this.pendingDeleteNotification = null;
                this.pendingDeleteEvent = null;
            }
        } finally {
            this.deleteConfirmSubmitting = false;
        }
    },
    async deleteNotification(notification, event = null) {
        const uuid = typeof notification?.uuid === 'string' ? notification.uuid : '';
        const deleteUrl = typeof notification?.deleteUrl === 'string' ? notification.deleteUrl : '';

        if (!uuid || !deleteUrl || this.deletingNotificationUuids.includes(uuid)) {
            return false;
        }

        this.deletingNotificationUuids = [...this.deletingNotificationUuids, uuid];

        try {
            const payload = await deleteNotificationByUrl(deleteUrl);

            this.removeNotification(uuid);

            if (typeof payload.unreadCount === 'number') {
                this.unreadCount = payload.unreadCount;
            }

            publishNotificationDeleted(uuid, payload);

            return true;
        } catch (_) {
            if (event?.target instanceof HTMLFormElement) {
                event.target.submit();
            }

            return false;
        } finally {
            this.deletingNotificationUuids = this.deletingNotificationUuids.filter((item) => item !== uuid);
        }
    },
    isDeletingNotification(notification) {
        const uuid = typeof notification?.uuid === 'string' ? notification.uuid : '';

        return uuid !== '' && this.deletingNotificationUuids.includes(uuid);
    },
    removeNotification(uuid) {
        const removed = this.notifications.find((notification) => notification.uuid === uuid);

        this.notifications = this.notifications.filter((notification) => notification.uuid !== uuid);

        if (removed && !removed.isRead && this.unreadCount > 0) {
            this.unreadCount -= 1;
        }
    },
    shouldSuppressNotification(notification) {
        return this.isDocumentActive() && this.isCurrentSupportThreadNotification(notification);
    },
    isDocumentActive() {
        const visible = document.visibilityState !== 'hidden';
        const focused = typeof document.hasFocus !== 'function' || document.hasFocus();

        return visible && focused;
    },
    isCurrentSupportThreadNotification(notification) {
        const targetPath = this.notificationPath(notification);
        const currentPath = this.currentPathname();

        return targetPath !== ''
            && currentPath !== ''
            && targetPath === currentPath
            && targetPath.includes('/support/');
    },
    notificationPath(notification) {
        const targetUrl = String(notification?.targetUrl || notification?.linkUrl || notification?.detailUrl || '').trim();

        if (targetUrl === '') {
            return '';
        }

        try {
            return new URL(targetUrl, window.location.origin).pathname;
        } catch (_) {
            return '';
        }
    },
    currentPathname() {
        try {
            return new URL(window.location.href, window.location.origin).pathname;
        } catch (_) {
            return String(window.location.pathname || '').trim();
        }
    },
    playNotificationSound() {
        if (!this.audioUrl) {
            return;
        }

        try {
            if (!this.notificationAudio) {
                this.notificationAudio = new Audio(this.audioUrl);
                this.notificationAudio.preload = 'auto';
            }

            this.notificationAudio.currentTime = 0;
            const promise = this.notificationAudio.play();

            if (promise && typeof promise.catch === 'function') {
                promise.catch(() => {});
            }
        } catch (_) {
        }
    },
    surfaceClass(type) {
        if (type === 'success') {
            return 'bg-emerald-50/70 dark:bg-emerald-500/10';
        }

        if (type === 'warning') {
            return 'bg-amber-50/70 dark:bg-amber-500/10';
        }

        if (type === 'error') {
            return 'bg-rose-50/70 dark:bg-rose-500/10';
        }

        return 'bg-sky-50/70 dark:bg-sky-500/10';
    },
    senderIconClass(notification) {
        return notificationSenderIconClass(notification);
    },
    normalizeNotification(notification) {
        return {
            ...notification,
            isRead: Boolean(notification?.isRead),
            unreadCount: Math.max(0, Number(notification?.unreadCount ?? (notification?.isRead ? 0 : 1))),
            senderAvatarRefreshUrl: typeof notification?.senderAvatarRefreshUrl === 'string'
                ? notification.senderAvatarRefreshUrl
                : '',
            avatarRefreshAttempted: false,
            avatarRefreshing: false,
        };
    },
    refreshExpiredNotificationAvatars() {
        this.notifications.forEach((notification) => {
            this.refreshNotificationAvatar(notification);
        });
    },
    async refreshNotificationAvatar(notification, force = false) {
        if (!notification || typeof notification !== 'object' || notification.avatarRefreshing) {
            return;
        }

        if (!force && !avatarUrlNeedsRefresh(notification.senderAvatarUrl)) {
            return;
        }

        notification.avatarRefreshing = true;

        try {
            const nextUrl = await fetchAvatarUrl(notification.senderAvatarRefreshUrl);

            if (nextUrl) {
                notification.senderAvatarUrl = nextUrl;
                notification.avatarRefreshAttempted = false;
            }
        } finally {
            notification.avatarRefreshing = false;
        }
    },
    handleNotificationAvatarError(notification) {
        if (!notification || typeof notification !== 'object' || notification.avatarRefreshAttempted) {
            return;
        }

        notification.avatarRefreshAttempted = true;

        if (!notification.senderAvatarRefreshUrl) {
            notification.senderAvatarUrl = null;

            return;
        }

        this.refreshNotificationAvatar(notification, true);
    },
    browserPushRequestHeaders() {
        return {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };
    },
    browserPushToast(type, message) {
        if (!message) {
            return;
        }

        window.dispatchEvent(new CustomEvent('toast', {
            detail: { type, message },
        }));
    },
    browserPushPermissionValue() {
        return typeof window.Notification?.permission === 'string' ? window.Notification.permission : 'default';
    },
    browserPushCanUse() {
        return window.isSecureContext !== false
            && 'serviceWorker' in navigator
            && 'PushManager' in window
            && 'Notification' in window;
    },
    async bootstrapBrowserPush() {
        if (!this.browserPush.serverEnabled) {
            return;
        }

        this.browserPushPermission = this.browserPushPermissionValue();
        this.browserPushSupported = this.browserPushCanUse();

        if (!this.browserPushSupported) {
            return;
        }

        this.browserPushBusy = true;

        try {
            await this.syncBrowserPushState();
        } finally {
            this.browserPushBusy = false;
        }
    },
    browserPushStatusText() {
        if (!this.browserPush.serverEnabled) {
            return '';
        }

        if (this.browserPushBusy) {
            return this.browserPush.labels.syncing || '';
        }

        if (!this.browserPushSupported) {
            return this.browserPush.labels.unsupported || '';
        }

        if (this.browserPushPermission === 'denied') {
            return this.browserPush.labels.blocked || '';
        }

        if (this.browserPushSubscribed) {
            return this.browserPush.labels.enabled || '';
        }

        if (this.browserPushPermission === 'granted') {
            return this.browserPush.labels.disabled || '';
        }

        return this.browserPush.labels.prompt || '';
    },
    browserPushStatusClass() {
        if (this.browserPushPermission === 'denied') {
            return 'text-error-600 dark:text-error-300';
        }

        if (this.browserPushSubscribed) {
            return 'text-success-700 dark:text-success-300';
        }

        return 'text-gray-500 dark:text-gray-400';
    },
    browserPushToggleLabel() {
        return this.browserPushSubscribed
            ? (this.browserPush.labels.disable || '')
            : (this.browserPush.labels.enable || '');
    },
    async ensureBrowserPushRegistration() {
        await navigator.serviceWorker.register('/sw.js');

        return navigator.serviceWorker.ready;
    },
    browserPushPayloadFromSubscription(subscription) {
        const payload = typeof subscription?.toJSON === 'function' ? subscription.toJSON() : {};
        const encodings = Array.isArray(window.PushManager?.supportedContentEncodings)
            ? window.PushManager.supportedContentEncodings
            : [];

        return {
            ...payload,
            contentEncoding: encodings.includes('aes128gcm')
                ? 'aes128gcm'
                : (encodings[0] || 'aes128gcm'),
        };
    },
    async ensureBrowserPushSubscription(registration) {
        let subscription = await registration.pushManager.getSubscription();

        // Permission has already been granted, so repairing a missing
        // subscription is silent and does not trigger a browser prompt.
        if (!subscription && this.browserPushPermission === 'granted') {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: browserPushBase64ToUint8Array(this.browserPush.publicKey),
            });
        }

        return subscription;
    },
    async syncBrowserPushState() {
        const registration = await this.ensureBrowserPushRegistration();

        this.browserPushPermission = this.browserPushPermissionValue();
        const subscription = await this.ensureBrowserPushSubscription(registration);
        this.browserPushSubscribed = Boolean(subscription?.endpoint);
        this.browserPushEndpoint = this.browserPushSubscribed ? String(subscription.endpoint || '') : '';

        if (subscription && this.browserPushPermission === 'granted') {
            try {
                await this.persistBrowserPushSubscription(subscription);
            } catch (_) {
            }
        }
    },
    async persistBrowserPushSubscription(subscription, showSuccessToast = false) {
        const payload = this.browserPushPayloadFromSubscription(subscription);
        const { response, payload: json } = await requestJsonWithSessionRecovery(this.browserPush.subscribeUrl, {
            method: 'POST',
            headers: this.browserPushRequestHeaders(),
            body: JSON.stringify(payload),
        });

        if (!response.ok) {
            throw new Error(
                firstPayloadError(json)
                || json?.message
                || this.browserPush.labels.enableFailed
                || 'Browser push could not be enabled.',
            );
        }

        this.browserPushSubscribed = true;
        this.browserPushEndpoint = String(subscription?.endpoint || this.browserPushEndpoint || '');

        if (showSuccessToast) {
            this.browserPushToast('success', json?.message || this.browserPush.labels.subscribed || '');
        }
    },
    async subscribeBrowserPush() {
        if (this.browserPushBusy) {
            return;
        }

        if (!this.browserPushSupported) {
            this.browserPushToast('warning', this.browserPush.labels.unsupported || '');
            return;
        }

        this.browserPushBusy = true;

        try {
            let permission = this.browserPushPermissionValue();

            if (permission !== 'granted') {
                permission = await window.Notification.requestPermission();
            }

            this.browserPushPermission = permission;

            if (permission !== 'granted') {
                if (permission === 'denied') {
                    this.browserPushToast('warning', this.browserPush.labels.blocked || '');
                }
                return;
            }

            const registration = await this.ensureBrowserPushRegistration();
            const subscription = await this.ensureBrowserPushSubscription(registration);

            await this.persistBrowserPushSubscription(subscription, true);
        } catch (error) {
            this.browserPushToast('danger', error?.message || this.browserPush.labels.enableFailed || '');
        } finally {
            this.browserPushBusy = false;
        }
    },
    async unsubscribeBrowserPush() {
        if (this.browserPushBusy) {
            return;
        }

        this.browserPushBusy = true;

        try {
            const registration = await this.ensureBrowserPushRegistration();
            const subscription = await registration.pushManager.getSubscription();
            const endpoint = String(subscription?.endpoint || this.browserPushEndpoint || '');

            if (subscription) {
                await subscription.unsubscribe().catch(() => false);
            }

            if (endpoint !== '') {
                const { response, payload: json } = await requestJsonWithSessionRecovery(this.browserPush.unsubscribeUrl, {
                    method: 'DELETE',
                    headers: this.browserPushRequestHeaders(),
                    body: JSON.stringify({ endpoint }),
                });

                if (!response.ok) {
                    throw new Error(
                        firstPayloadError(json)
                        || json?.message
                        || this.browserPush.labels.disableFailed
                        || 'Browser push could not be disabled.',
                    );
                }

                this.browserPushToast('success', json?.message || this.browserPush.labels.unsubscribed || '');
            } else {
                this.browserPushToast('success', this.browserPush.labels.unsubscribed || '');
            }

            this.browserPushSubscribed = false;
            this.browserPushEndpoint = '';
        } catch (error) {
            this.browserPushToast('danger', error?.message || this.browserPush.labels.disableFailed || '');
        } finally {
            this.browserPushBusy = false;
        }
    },
    async toggleBrowserPush() {
        if (this.browserPushSubscribed) {
            await this.unsubscribeBrowserPush();
            return;
        }

        await this.subscribeBrowserPush();
    },
});
window.languageDropdown = (config = {}) => ({
    dropdownOpen: false,
    panelStyle: '',
    align: typeof config.align === 'string' ? config.align : 'responsive',
    currentLocale: typeof config.currentLocale === 'string' ? config.currentLocale : '',
    persistUrl: typeof config.persistUrl === 'string' ? config.persistUrl : '',
    csrfToken: document.querySelector('meta[name="csrf-token"]')?.content ?? '',
    liveSearch: window.location.search,
    localeHref(href) {
        return localeHrefWithSearch(href, this.liveSearch, window.location.origin);
    },
    toggleDropdown() {
        this.dropdownOpen = !this.dropdownOpen;

        if (this.dropdownOpen) {
            this.liveSearch = window.location.search;
            this.$nextTick(() => this.updatePosition());
        }
    },
    closeDropdown() {
        this.dropdownOpen = false;
    },
    repositionIfOpen() {
        if (!this.dropdownOpen) {
            return;
        }

        this.$nextTick(() => this.updatePosition());
    },
    async changeLanguage(event, locale, href) {
        this.closeDropdown();

        if (
            event?.defaultPrevented
            || event?.button !== 0
            || event?.metaKey
            || event?.ctrlKey
            || event?.shiftKey
            || event?.altKey
            || !this.persistUrl
            || locale === this.currentLocale
            || typeof href !== 'string'
            || href === ''
        ) {
            return;
        }

        event.preventDefault();

        try {
            await requestJsonWithSessionRecovery(this.persistUrl, {
                method: 'PATCH',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                    'X-CSRF-TOKEN': this.csrfToken,
                },
                body: JSON.stringify({ locale }),
            }, { onCsrfMismatch: 'ignore' });
        } finally {
            window.location.assign(href);
        }
    },
    updatePosition() {
        const trigger = this.$refs.trigger;
        const panel = this.$refs.panel;

        if (!trigger || !panel) {
            return;
        }

        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        const viewportPadding = viewportWidth < 640 ? 8 : 12;
        const gap = viewportWidth < 640 ? 10 : 12;
        const triggerRect = trigger.getBoundingClientRect();
        const panelRect = panel.getBoundingClientRect();
        const panelWidth = Math.min(
            panelRect.width || Math.min(192, viewportWidth - (viewportPadding * 2)),
            viewportWidth - (viewportPadding * 2)
        );
        const preferredLeft = this.align === 'right'
            ? triggerRect.right - panelWidth
            : triggerRect.left + ((triggerRect.width - panelWidth) / 2);
        const minLeft = viewportPadding;
        const maxLeft = Math.max(viewportPadding, viewportWidth - panelWidth - viewportPadding);
        const left = Math.min(Math.max(preferredLeft, minLeft), maxLeft);
        const panelHeight = panelRect.height || Math.min(320, viewportHeight - (viewportPadding * 2));
        const spaceBelow = Math.max(0, viewportHeight - triggerRect.bottom - gap - viewportPadding);
        const spaceAbove = Math.max(0, triggerRect.top - gap - viewportPadding);
        const openAbove = spaceBelow < Math.min(panelHeight, 240) && spaceAbove > spaceBelow;
        const maxHeight = Math.max(160, openAbove ? spaceAbove : spaceBelow);
        const top = openAbove
            ? Math.max(viewportPadding, triggerRect.top - gap - Math.min(panelHeight, maxHeight))
            : Math.min(triggerRect.bottom + gap, viewportHeight - viewportPadding - Math.min(panelHeight, maxHeight));

        this.panelStyle = `left:${left}px;top:${top}px;max-height:${maxHeight}px;`;
    },
});
window.themeDropdown = (config = {}) => ({
    dropdownOpen: false,
    panelStyle: '',
    align: typeof config.align === 'string' ? config.align : 'responsive',
    toggleDropdown() {
        if (this.dropdownOpen) {
            this.closeDropdown();
            return;
        }

        this.openDropdown();
    },
    openDropdown() {
        this.dropdownOpen = true;
        this.$nextTick(() => {
            this.updatePosition();
            this.focusSelectedOption();
        });
    },
    closeDropdown() {
        this.dropdownOpen = false;
    },
    closeAndFocusTrigger() {
        this.closeDropdown();
        this.$nextTick(() => this.$refs.trigger?.focus());
    },
    repositionIfOpen() {
        if (!this.dropdownOpen) {
            return;
        }

        this.$nextTick(() => this.updatePosition());
    },
    selectTheme(mode) {
        this.$store.theme.setMode(mode);
        this.closeAndFocusTrigger();
    },
    themeOptions() {
        return Array.from(this.$refs.panel?.querySelectorAll('[data-theme-option]') ?? []);
    },
    focusSelectedOption() {
        const selected = this.themeOptions()
            .find((option) => option.dataset.themeMode === this.$store.theme.mode);

        (selected ?? this.themeOptions()[0])?.focus();
    },
    moveOptionFocus(direction) {
        const options = this.themeOptions();

        if (options.length === 0) {
            return;
        }

        const currentIndex = options.indexOf(document.activeElement);
        const nextIndex = currentIndex < 0
            ? 0
            : (currentIndex + direction + options.length) % options.length;

        options[nextIndex]?.focus();
    },
    focusBoundaryOption(position) {
        const options = this.themeOptions();
        const target = position === 'last' ? options[options.length - 1] : options[0];

        target?.focus();
    },
    updatePosition() {
        const trigger = this.$refs.trigger;
        const panel = this.$refs.panel;

        if (!trigger || !panel) {
            return;
        }

        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        const viewportPadding = viewportWidth < 640 ? 8 : 12;
        const gap = viewportWidth < 640 ? 10 : 12;
        const triggerRect = trigger.getBoundingClientRect();
        const panelRect = panel.getBoundingClientRect();
        const panelWidth = Math.min(
            panelRect.width || Math.min(208, viewportWidth - (viewportPadding * 2)),
            viewportWidth - (viewportPadding * 2)
        );
        const preferredLeft = this.align === 'right'
            ? triggerRect.right - panelWidth
            : triggerRect.left + ((triggerRect.width - panelWidth) / 2);
        const minLeft = viewportPadding;
        const maxLeft = Math.max(viewportPadding, viewportWidth - panelWidth - viewportPadding);
        const left = Math.min(Math.max(preferredLeft, minLeft), maxLeft);
        const panelHeight = panelRect.height || Math.min(240, viewportHeight - (viewportPadding * 2));
        const spaceBelow = Math.max(0, viewportHeight - triggerRect.bottom - gap - viewportPadding);
        const spaceAbove = Math.max(0, triggerRect.top - gap - viewportPadding);
        const openAbove = spaceBelow < Math.min(panelHeight, 200) && spaceAbove > spaceBelow;
        const maxHeight = Math.max(160, openAbove ? spaceAbove : spaceBelow);
        const top = openAbove
            ? Math.max(viewportPadding, triggerRect.top - gap - Math.min(panelHeight, maxHeight))
            : Math.min(triggerRect.bottom + gap, viewportHeight - viewportPadding - Math.min(panelHeight, maxHeight));

        this.panelStyle = `left:${left}px;top:${top}px;max-height:${maxHeight}px;`;
    },
});
window.notificationPage = (config = {}) => ({
    notifications: Array.isArray(config.notifications) ? config.notifications : [],
    totalCount: Number(config.totalCount ?? 0),
    unreadCount: Number(config.unreadCount ?? 0),
    currentDeviceId: Number(config.currentDeviceId ?? 0),
    activeFilter: 'all',
    markingAllRead: false,
    deletingNotificationUuids: [],
    deleteConfirmOpen: false,
    deleteConfirmSubmitting: false,
    pendingDeleteNotification: null,
    pendingDeleteEvent: null,
    perPage: Number(config.perPage ?? 15),
    currentPage: Number(config.currentPage ?? 1),
    channelName: typeof config.channelName === 'string' ? config.channelName : '',
    markAllReadUrl: typeof config.markAllReadUrl === 'string' ? config.markAllReadUrl : '',
    echoChannel: null,
    browserPush: {
        serverEnabled: Boolean(config.browserPush?.serverEnabled),
        publicKey: typeof config.browserPush?.publicKey === 'string' ? config.browserPush.publicKey : '',
        subscribeUrl: typeof config.browserPush?.subscribeUrl === 'string' ? config.browserPush.subscribeUrl : '',
        unsubscribeUrl: typeof config.browserPush?.unsubscribeUrl === 'string' ? config.browserPush.unsubscribeUrl : '',
        labels: typeof config.browserPush?.labels === 'object' && config.browserPush?.labels
            ? config.browserPush.labels
            : {},
    },
    browserPushSupported: false,
    browserPushBusy: false,
    browserPushPermission: 'default',
    browserPushSubscribed: false,
    browserPushEndpoint: '',
    labels: {
        summary: config.summary ?? '',
        summaryNoUnread: config.summaryNoUnread ?? '',
        emptyTitle: config.emptyTitle ?? '',
        emptyText: config.emptyText ?? '',
        emptyMessage: config.emptyMessage ?? '',
        allLabel: config.allLabel ?? 'All',
        readLabel: config.readLabel ?? 'Read',
        unreadLabel: config.unreadLabel ?? 'Unread',
    },
    init() {
        this.notifications = this.notifications.map((notification) => this.normalizeNotification(notification));
        this.refreshExpiredNotificationAvatars();
        this.connectRealtime();
        this.bootstrapBrowserPush();
        window.addEventListener('notifications:deleted', (event) => this.applyExternalDeletion(event.detail));
    },
    async connectRealtime() {
        if (!this.channelName || this.echoChannel) {
            return;
        }

        const echo = window.Echo || (typeof window.ensureEcho === 'function' ? await window.ensureEcho() : null);

        if (!echo || this.echoChannel || !this.channelName) {
            return;
        }

        this.echoChannel = echo.private(this.channelName);
        this.echoChannel.listen('.notifications.updated', (payload) => this.applyRealtimeUpdate(payload));
    },
    summaryText() {
        const template = this.unreadCount > 0 ? this.labels.summary : this.labels.summaryNoUnread;

        return String(template)
            .replace(':total', String(this.totalCount))
            .replace(':unread', String(this.unreadCount));
    },
    setFilter(filter) {
        if (!['all', 'read', 'unread'].includes(filter)) {
            return;
        }

        this.activeFilter = filter;
    },
    filterCount(filter) {
        if (filter === 'unread') {
            return this.unreadCount;
        }

        if (filter === 'read') {
            return Math.max(0, this.totalCount - this.unreadCount);
        }

        return this.totalCount;
    },
    filteredNotifications() {
        if (this.activeFilter === 'unread') {
            return this.notifications.filter((notification) => !notification.isRead);
        }

        if (this.activeFilter === 'read') {
            return this.notifications.filter((notification) => notification.isRead);
        }

        return this.notifications;
    },
    applyRealtimeUpdate(payload) {
        if (!payload || typeof payload !== 'object') {
            return;
        }

        if (payload.sessionTargeted === true || Number(payload.excludedDeviceId ?? 0) > 0) {
            if (this.currentDeviceId <= 0) {
                return;
            }

            const targetDeviceIds = Array.isArray(payload.targetDeviceIds)
                ? payload.targetDeviceIds.map((deviceId) => Number(deviceId))
                : [];

            if (
                Number(payload.excludedDeviceId) === this.currentDeviceId
                || targetDeviceIds.length === 0
                || !targetDeviceIds.includes(this.currentDeviceId)
            ) {
                return;
            }
        }

        if (payload.action === 'created' && payload.notification) {
            this.prependNotification(payload.notification);
        }

        if (payload.action === 'read' && typeof payload.notificationUuid === 'string') {
            this.markNotificationAsRead(payload.notificationUuid);
        }

        if (payload.action === 'read_all') {
            this.markManyNotificationsAsRead(Array.isArray(payload.notificationUuids) ? payload.notificationUuids : []);
        }

        if (payload.action === 'deleted' && typeof payload.notificationUuid === 'string') {
            this.removeNotification(payload.notificationUuid);
        }

        const deviceCounts = payload.countsByDeviceId?.[String(this.currentDeviceId)] ?? null;
        const nextUnreadCount = typeof deviceCounts?.unreadCount === 'number'
            ? deviceCounts.unreadCount
            : payload.unreadCount;
        const nextTotalCount = typeof deviceCounts?.totalCount === 'number'
            ? deviceCounts.totalCount
            : payload.totalCount;

        if (typeof nextUnreadCount === 'number') {
            this.unreadCount = nextUnreadCount;
        }

        if (typeof nextTotalCount === 'number') {
            this.totalCount = nextTotalCount;
        }
    },
    async markAllRead() {
        if (!this.markAllReadUrl || this.markingAllRead) {
            return;
        }

        this.markingAllRead = true;

        try {
            const { response, payload, csrfMismatch } = await requestJsonWithSessionRecovery(this.markAllReadUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
            });

            if (csrfMismatch) {
                return;
            }

            if (!response.ok) {
                throw new Error(payload.message || 'Mark all read failed');
            }

            this.markManyNotificationsAsRead([]);
            this.unreadCount = Number(payload.unreadCount ?? 0);
            this.totalCount = Number(payload.totalCount ?? this.totalCount);
        } catch (_) {
            const form = document.createElement('form');
            const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
            form.method = 'POST';
            form.action = this.markAllReadUrl;
            form.style.display = 'none';

            if (token !== '') {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = '_token';
                input.value = token;
                form.appendChild(input);
            }

            document.body.appendChild(form);
            form.submit();
        } finally {
            this.markingAllRead = false;
        }
    },
    applyExternalDeletion(payload) {
        if (!payload || typeof payload !== 'object') {
            return;
        }

        if (typeof payload.notificationUuid === 'string') {
            this.removeNotification(payload.notificationUuid);
        }

        if (typeof payload.unreadCount === 'number') {
            this.unreadCount = payload.unreadCount;
        }

        if (typeof payload.totalCount === 'number') {
            this.totalCount = payload.totalCount;
        }
    },
    prependNotification(notification) {
        const exists = this.notifications.some((item) => item.uuid === notification.uuid);

        if (!exists) {
            this.totalCount += 1;
        }

        if (this.currentPage !== 1) {
            return;
        }

        this.notifications = [
            this.normalizeNotification(notification),
            ...this.notifications.filter((item) => item.uuid !== notification.uuid),
        ].slice(0, this.perPage);
    },
    markNotificationAsRead(uuid) {
        this.notifications = this.notifications.map((notification) => (
            notification.uuid === uuid ? { ...notification, isRead: true } : notification
        ));
    },
    markManyNotificationsAsRead(notificationUuids) {
        if (notificationUuids.length === 0) {
            this.notifications = this.notifications.map((notification) => ({ ...notification, isRead: true }));
            return;
        }

        const uuidSet = new Set(notificationUuids);
        this.notifications = this.notifications.map((notification) => (
            uuidSet.has(notification.uuid) ? { ...notification, isRead: true } : notification
        ));
    },
    requestDeleteNotification(notification, event = null) {
        if (!notification || typeof notification !== 'object') {
            return;
        }

        this.pendingDeleteNotification = notification;
        this.pendingDeleteEvent = event;
        this.deleteConfirmOpen = true;
    },
    cancelDeleteNotification() {
        if (this.deleteConfirmSubmitting) {
            return;
        }

        this.deleteConfirmOpen = false;
        this.pendingDeleteNotification = null;
        this.pendingDeleteEvent = null;
    },
    async confirmDeleteNotification() {
        if (!this.pendingDeleteNotification || this.deleteConfirmSubmitting) {
            return;
        }

        this.deleteConfirmSubmitting = true;

        try {
            const deleted = await this.deleteNotification(this.pendingDeleteNotification, this.pendingDeleteEvent);

            if (deleted) {
                this.deleteConfirmOpen = false;
                this.pendingDeleteNotification = null;
                this.pendingDeleteEvent = null;
            }
        } finally {
            this.deleteConfirmSubmitting = false;
        }
    },
    async deleteNotification(notification, event = null) {
        const uuid = typeof notification?.uuid === 'string' ? notification.uuid : '';
        const deleteUrl = typeof notification?.deleteUrl === 'string' ? notification.deleteUrl : '';

        if (!uuid || !deleteUrl || this.deletingNotificationUuids.includes(uuid)) {
            return false;
        }

        this.deletingNotificationUuids = [...this.deletingNotificationUuids, uuid];

        try {
            const payload = await deleteNotificationByUrl(deleteUrl);

            this.removeNotification(uuid);

            if (typeof payload.unreadCount === 'number') {
                this.unreadCount = payload.unreadCount;
            }

            if (typeof payload.totalCount === 'number') {
                this.totalCount = payload.totalCount;
            }

            publishNotificationDeleted(uuid, payload);

            return true;
        } catch (_) {
            if (event?.target instanceof HTMLFormElement) {
                event.target.submit();
            }

            return false;
        } finally {
            this.deletingNotificationUuids = this.deletingNotificationUuids.filter((item) => item !== uuid);
        }
    },
    isDeletingNotification(notification) {
        const uuid = typeof notification?.uuid === 'string' ? notification.uuid : '';

        return uuid !== '' && this.deletingNotificationUuids.includes(uuid);
    },
    removeNotification(uuid) {
        const removed = this.notifications.find((notification) => notification.uuid === uuid);

        this.notifications = this.notifications.filter((notification) => notification.uuid !== uuid);

        if (!removed) {
            return;
        }

        if (this.totalCount > 0) {
            this.totalCount -= 1;
        }

        if (!removed.isRead && this.unreadCount > 0) {
            this.unreadCount -= 1;
        }
    },
    senderIconClass(notification) {
        return notificationSenderIconClass(notification);
    },
    normalizeNotification(notification) {
        return {
            ...notification,
            isRead: Boolean(notification?.isRead),
            unreadCount: Math.max(0, Number(notification?.unreadCount ?? (notification?.isRead ? 0 : 1))),
            senderAvatarRefreshUrl: typeof notification?.senderAvatarRefreshUrl === 'string'
                ? notification.senderAvatarRefreshUrl
                : '',
            avatarRefreshAttempted: false,
            avatarRefreshing: false,
        };
    },
    refreshExpiredNotificationAvatars() {
        this.notifications.forEach((notification) => {
            this.refreshNotificationAvatar(notification);
        });
    },
    async refreshNotificationAvatar(notification, force = false) {
        if (!notification || typeof notification !== 'object' || notification.avatarRefreshing) {
            return;
        }

        if (!force && !avatarUrlNeedsRefresh(notification.senderAvatarUrl)) {
            return;
        }

        notification.avatarRefreshing = true;

        try {
            const nextUrl = await fetchAvatarUrl(notification.senderAvatarRefreshUrl);

            if (nextUrl) {
                notification.senderAvatarUrl = nextUrl;
                notification.avatarRefreshAttempted = false;
            }
        } finally {
            notification.avatarRefreshing = false;
        }
    },
    handleNotificationAvatarError(notification) {
        if (!notification || typeof notification !== 'object' || notification.avatarRefreshAttempted) {
            return;
        }

        notification.avatarRefreshAttempted = true;

        if (!notification.senderAvatarRefreshUrl) {
            notification.senderAvatarUrl = null;

            return;
        }

        this.refreshNotificationAvatar(notification, true);
    },
    browserPushRequestHeaders() {
        return {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };
    },
    browserPushToast(type, message) {
        if (!message) {
            return;
        }

        window.dispatchEvent(new CustomEvent('toast', {
            detail: { type, message },
        }));
    },
    browserPushPermissionValue() {
        return typeof window.Notification?.permission === 'string' ? window.Notification.permission : 'default';
    },
    browserPushCanUse() {
        return window.isSecureContext !== false
            && 'serviceWorker' in navigator
            && 'PushManager' in window
            && 'Notification' in window;
    },
    async bootstrapBrowserPush() {
        if (!this.browserPush.serverEnabled) {
            return;
        }

        this.browserPushPermission = this.browserPushPermissionValue();
        this.browserPushSupported = this.browserPushCanUse();

        if (!this.browserPushSupported) {
            return;
        }

        this.browserPushBusy = true;

        try {
            await this.syncBrowserPushState();
        } finally {
            this.browserPushBusy = false;
        }
    },
    browserPushStatusText() {
        if (!this.browserPush.serverEnabled) {
            return '';
        }

        if (this.browserPushBusy) {
            return this.browserPush.labels.syncing || '';
        }

        if (!this.browserPushSupported) {
            return this.browserPush.labels.unsupported || '';
        }

        if (this.browserPushPermission === 'denied') {
            return this.browserPush.labels.blocked || '';
        }

        if (this.browserPushSubscribed) {
            return this.browserPush.labels.enabled || '';
        }

        if (this.browserPushPermission === 'granted') {
            return this.browserPush.labels.disabled || '';
        }

        return this.browserPush.labels.prompt || '';
    },
    browserPushStatusClass() {
        if (this.browserPushPermission === 'denied') {
            return 'text-error-600 dark:text-error-300';
        }

        if (this.browserPushSubscribed) {
            return 'text-success-700 dark:text-success-300';
        }

        return 'text-gray-500 dark:text-gray-400';
    },
    browserPushToggleLabel() {
        return this.browserPushSubscribed
            ? (this.browserPush.labels.disable || '')
            : (this.browserPush.labels.enable || '');
    },
    async ensureBrowserPushRegistration() {
        await navigator.serviceWorker.register('/sw.js');

        return navigator.serviceWorker.ready;
    },
    browserPushPayloadFromSubscription(subscription) {
        const payload = typeof subscription?.toJSON === 'function' ? subscription.toJSON() : {};
        const encodings = Array.isArray(window.PushManager?.supportedContentEncodings)
            ? window.PushManager.supportedContentEncodings
            : [];

        return {
            ...payload,
            contentEncoding: encodings.includes('aes128gcm')
                ? 'aes128gcm'
                : (encodings[0] || 'aes128gcm'),
        };
    },
    async ensureBrowserPushSubscription(registration) {
        let subscription = await registration.pushManager.getSubscription();

        // Permission has already been granted, so repairing a missing
        // subscription is silent and does not trigger a browser prompt.
        if (!subscription && this.browserPushPermission === 'granted') {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: browserPushBase64ToUint8Array(this.browserPush.publicKey),
            });
        }

        return subscription;
    },
    async syncBrowserPushState() {
        const registration = await this.ensureBrowserPushRegistration();

        this.browserPushPermission = this.browserPushPermissionValue();
        const subscription = await this.ensureBrowserPushSubscription(registration);
        this.browserPushSubscribed = Boolean(subscription?.endpoint);
        this.browserPushEndpoint = this.browserPushSubscribed ? String(subscription.endpoint || '') : '';

        if (subscription && this.browserPushPermission === 'granted') {
            try {
                await this.persistBrowserPushSubscription(subscription);
            } catch (_) {
            }
        }
    },
    async persistBrowserPushSubscription(subscription, showSuccessToast = false) {
        const payload = this.browserPushPayloadFromSubscription(subscription);
        const { response, payload: json } = await requestJsonWithSessionRecovery(this.browserPush.subscribeUrl, {
            method: 'POST',
            headers: this.browserPushRequestHeaders(),
            body: JSON.stringify(payload),
        });

        if (!response.ok) {
            throw new Error(
                firstPayloadError(json)
                || json?.message
                || this.browserPush.labels.enableFailed
                || 'Browser push could not be enabled.',
            );
        }

        this.browserPushSubscribed = true;
        this.browserPushEndpoint = String(subscription?.endpoint || this.browserPushEndpoint || '');

        if (showSuccessToast) {
            this.browserPushToast('success', json?.message || this.browserPush.labels.subscribed || '');
        }
    },
    async subscribeBrowserPush() {
        if (this.browserPushBusy) {
            return;
        }

        if (!this.browserPushSupported) {
            this.browserPushToast('warning', this.browserPush.labels.unsupported || '');
            return;
        }

        this.browserPushBusy = true;

        try {
            let permission = this.browserPushPermissionValue();

            if (permission !== 'granted') {
                permission = await window.Notification.requestPermission();
            }

            this.browserPushPermission = permission;

            if (permission !== 'granted') {
                if (permission === 'denied') {
                    this.browserPushToast('warning', this.browserPush.labels.blocked || '');
                }
                return;
            }

            const registration = await this.ensureBrowserPushRegistration();
            const subscription = await this.ensureBrowserPushSubscription(registration);

            await this.persistBrowserPushSubscription(subscription, true);
        } catch (error) {
            this.browserPushToast('danger', error?.message || this.browserPush.labels.enableFailed || '');
        } finally {
            this.browserPushBusy = false;
        }
    },
    async unsubscribeBrowserPush() {
        if (this.browserPushBusy) {
            return;
        }

        this.browserPushBusy = true;

        try {
            const registration = await this.ensureBrowserPushRegistration();
            const subscription = await registration.pushManager.getSubscription();
            const endpoint = String(subscription?.endpoint || this.browserPushEndpoint || '');

            if (subscription) {
                await subscription.unsubscribe().catch(() => false);
            }

            if (endpoint !== '') {
                const { response, payload: json } = await requestJsonWithSessionRecovery(this.browserPush.unsubscribeUrl, {
                    method: 'DELETE',
                    headers: this.browserPushRequestHeaders(),
                    body: JSON.stringify({ endpoint }),
                });

                if (!response.ok) {
                    throw new Error(
                        firstPayloadError(json)
                        || json?.message
                        || this.browserPush.labels.disableFailed
                        || 'Browser push could not be disabled.',
                    );
                }

                this.browserPushToast('success', json?.message || this.browserPush.labels.unsubscribed || '');
            } else {
                this.browserPushToast('success', this.browserPush.labels.unsubscribed || '');
            }

            this.browserPushSubscribed = false;
            this.browserPushEndpoint = '';
        } catch (error) {
            this.browserPushToast('danger', error?.message || this.browserPush.labels.disableFailed || '');
        } finally {
            this.browserPushBusy = false;
        }
    },
    async toggleBrowserPush() {
        if (this.browserPushSubscribed) {
            await this.unsubscribeBrowserPush();
            return;
        }

        await this.subscribeBrowserPush();
    },
});

const supportFileIdentity = (file) => {
    if (!(file instanceof File)) {
        return '';
    }

    return [
        String(file.name || ''),
        String(file.type || ''),
        String(file.size || 0),
        String(file.lastModified || 0),
    ].join('::');
};

const supportFilesFromTransfer = (transfer) => {
    if (!transfer) {
        return [];
    }

    const itemFiles = Array.from(transfer.items || [])
        .filter((item) => item?.kind === 'file')
        .map((item) => item.getAsFile())
        .filter((file) => file instanceof File);

    if (itemFiles.length > 0) {
        return itemFiles;
    }

    return Array.from(transfer.files || []).filter((file) => file instanceof File);
};

const supportExtensionForMimeType = (type) => {
    switch (String(type || '').toLowerCase()) {
        case 'image/jpeg':
            return 'jpg';
        case 'image/png':
            return 'png';
        case 'image/webp':
            return 'webp';
        default:
            return 'bin';
    }
};

const supportPresenceClientIdStorageKey = 'edugames:support-presence-client-id';

const createSupportPresenceClientId = () => {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID().replace(/[^A-Za-z0-9_-]/g, '');
    }

    return `support_${Date.now()}_${Math.random().toString(36).slice(2, 12)}`;
};

const resolveSupportPresenceClientId = () => {
    try {
        const storage = window.sessionStorage;
        const existing = String(storage.getItem(supportPresenceClientIdStorageKey) || '').trim();

        if (existing !== '') {
            return existing;
        }

        const nextId = createSupportPresenceClientId();
        storage.setItem(supportPresenceClientIdStorageKey, nextId);

        return nextId;
    } catch (_) {
        return createSupportPresenceClientId();
    }
};

// Escaped first, then only our own anchors/tags are inserted. Support messages are
// user-authored, so the renderer deliberately supports a small, safe Markdown subset
// instead of trusting arbitrary HTML from a chat message.
const SUPPORT_LINK_PATTERN = /(?:https?:\/\/|www\.)[^\s<]+|(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:uz|com|net|org|ru|info|io|dev|app|edu|gov|me|biz)(?![a-z0-9-])(?:\/[^\s<]*)?/gi;

const SUPPORT_HTML_ESCAPES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

const escapeSupportHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => SUPPORT_HTML_ESCAPES[ch]);

const linkifyEscapedSupportText = (value) => String(value ?? '').replace(SUPPORT_LINK_PATTERN, (match) => {
    const trimmed = match.replace(/(?:[.,;:!?)\]]|&quot;|&#39;)+$/, '');

    if (trimmed === '') {
        return match;
    }

    const href = /^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`;

    return `<a href="${href}" target="_blank" rel="noopener noreferrer nofollow" class="underline decoration-1 underline-offset-2 transition hover:opacity-80">${trimmed}</a>${match.slice(trimmed.length)}`;
});

const linkifySupportText = (value) => linkifyEscapedSupportText(escapeSupportHtml(value));

const renderSupportInlineMarkdown = (value) => {
    let html = escapeSupportHtml(value);
    const protectedParts = [];
    const protect = (part) => {
        const token = `\u0000SUPPORT_${protectedParts.length}\u0000`;
        protectedParts.push(part);

        return token;
    };

    html = html.replace(/`([^`\n]+)`/g, (_, code) => protect(`<code>${code}</code>`));
    html = html.replace(/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/gi, (_, label, url) => (
        protect(`<a href="${url}" target="_blank" rel="noopener noreferrer nofollow" class="underline decoration-1 underline-offset-2 transition hover:opacity-80">${label}</a>`)
    ));
    // Links are resolved and held aside before emphasis runs: an underscore inside a
    // URL or an identifier is not emphasis, and running emphasis first truncated the
    // link at the first one.
    html = linkifyEscapedSupportText(html);
    html = html.replace(/<a\b[^>]*>.*?<\/a>/gi, (anchor) => protect(anchor));
    html = html.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/(^|[^\w])__([^_\n]+)__(?![\w])/g, '$1<strong>$2</strong>');
    html = html.replace(/~~([^~\n]+)~~/g, '<del>$1</del>');
    html = html.replace(/\*([^*\n]+)\*/g, '<em>$1</em>');
    html = html.replace(/(^|[^\w])_([^_\n]+)_(?![\w])/g, '$1<em>$2</em>');

    return html.replace(/\u0000SUPPORT_(\d+)\u0000/g, (_, index) => protectedParts[Number(index)] ?? '');
};

const renderSupportMarkdown = (value) => {
    const lines = String(value ?? '').replace(/\r\n?/g, '\n').split('\n');
    const blocks = [];
    let paragraph = [];
    let listType = null;
    let listItems = [];
    let quoteLines = [];
    let codeLines = [];
    let inCode = false;

    const flushParagraph = () => {
        if (paragraph.length === 0) {
            return;
        }

        blocks.push(`<p>${paragraph.map((line) => renderSupportInlineMarkdown(line)).join('<br>')}</p>`);
        paragraph = [];
    };
    const flushList = () => {
        if (!listType || listItems.length === 0) {
            return;
        }

        blocks.push(`<${listType}>${listItems.map((item) => `<li>${renderSupportInlineMarkdown(item)}</li>`).join('')}</${listType}>`);
        listType = null;
        listItems = [];
    };
    const flushQuote = () => {
        if (quoteLines.length === 0) {
            return;
        }

        blocks.push(`<blockquote>${quoteLines.map((line) => renderSupportInlineMarkdown(line)).join('<br>')}</blockquote>`);
        quoteLines = [];
    };
    const flushCode = () => {
        blocks.push(`<pre><code>${escapeSupportHtml(codeLines.join('\n'))}</code></pre>`);
        codeLines = [];
    };

    lines.forEach((line) => {
        const trimmed = line.trim();

        if (inCode) {
            if (/^```/.test(trimmed)) {
                flushCode();
                inCode = false;
            } else {
                codeLines.push(line);
            }

            return;
        }

        if (/^```/.test(trimmed)) {
            flushParagraph();
            flushList();
            flushQuote();
            inCode = true;

            return;
        }

        if (trimmed === '') {
            flushParagraph();
            flushList();
            flushQuote();

            return;
        }

        const heading = line.match(/^\s*(#{1,3})\s+(.+?)\s*#*\s*$/);
        if (heading) {
            flushParagraph();
            flushList();
            flushQuote();
            const level = heading[1].length;
            blocks.push(`<h${level}>${renderSupportInlineMarkdown(heading[2])}</h${level}>`);

            return;
        }

        const unordered = line.match(/^\s*[-*+]\s+(.+)$/);
        const ordered = line.match(/^\s*\d+[.)]\s+(.+)$/);
        if (unordered || ordered) {
            flushParagraph();
            flushQuote();
            const nextType = unordered ? 'ul' : 'ol';

            if (listType && listType !== nextType) {
                flushList();
            }

            listType = nextType;
            listItems.push((unordered || ordered)[1]);

            return;
        }

        const quote = line.match(/^\s*>\s?(.*)$/);
        if (quote) {
            flushParagraph();
            flushList();
            quoteLines.push(quote[1]);

            return;
        }

        flushList();
        flushQuote();
        paragraph.push(line);
    });

    if (inCode) {
        flushCode();
    }
    flushParagraph();
    flushList();
    flushQuote();

    return blocks.join('');
};
window.supportTicketPage = (config = {}) => ({
    ticket: config.ticket && typeof config.ticket === 'object' ? config.ticket : {},
    counterpart: config.counterpart && typeof config.counterpart === 'object' ? config.counterpart : null,
    messages: Array.isArray(config.messages) ? config.messages : [],
    hasOlderMessages: Boolean(config.hasOlderMessages),
    lastReadMessageId: Number(config.lastReadMessageId ?? 0),
    messageMaxLength: Math.max(1, Number(config.messageMaxLength ?? 8000)),
    loadingOlderMessages: false,
    channelName: typeof config.channelName === 'string' ? config.channelName : '',
    currentUserRef: typeof config.currentUserRef === 'string' ? config.currentUserRef : '',
    currentUser: config.currentUser && typeof config.currentUser === 'object' ? config.currentUser : null,
    canManageMessages: Boolean(config.canManageMessages),
    canReply: Boolean(config.canReply),
    canClose: Boolean(config.canClose),
    canReopen: Boolean(config.canReopen),
    cannedReplies: Array.isArray(config.cannedReplies) ? config.cannedReplies : [],
    cannedRepliesOpen: false,
    cannedQuery: '',
    cannedActiveIndex: 0,
    showCounterpartPresence: config.showCounterpartPresence !== false,
    showReadReceipts: config.showReadReceipts !== false,
    urls: {
        reply: config.urls?.reply ?? '',
        close: config.urls?.close ?? '',
        reopen: config.urls?.reopen ?? '',
        presence: config.urls?.presence ?? '',
        updateMessage: config.urls?.updateMessage ?? '',
        deleteMessage: config.urls?.deleteMessage ?? '',
        olderMessages: config.urls?.olderMessages ?? '',
        aiFeedback: config.urls?.aiFeedback ?? '',
    },
    isTicketOwner: Boolean(config.isTicketOwner),
    upload: {
        maxFiles: Number(config.upload?.maxFiles ?? 5),
        maxFileBytes: Number(config.upload?.maxFileBytes ?? 0),
        maxTotalBytes: Number(config.upload?.maxTotalBytes ?? 0),
        preferredImageMaxBytes: Number(config.upload?.preferredImageMaxBytes ?? 0),
        imageMaxDimension: Number(config.upload?.imageMaxDimension ?? 2400),
    },
    labels: {
        messageActions: config.labels?.messageActions ?? '',
        close: config.labels?.close ?? '',
        reply: config.labels?.reply ?? 'Reply',
        edit: config.labels?.edit ?? 'Edit',
        delete: config.labels?.delete ?? 'Delete',
        copy: config.labels?.copy ?? 'Copy',
        replyingTo: config.labels?.replyingTo ?? 'Replying to',
        editingMessage: config.labels?.editingMessage ?? 'Editing message',
        editTextOnly: config.labels?.editTextOnly ?? 'Editing changes the message text only.',
        markdownHint: config.labels?.markdownHint ?? 'Markdown: **bold**, *italic*, `code`, [link](https://...)',
        edited: config.labels?.edited ?? 'edited',
        messageDeleted: config.labels?.messageDeleted ?? 'Message deleted.',
        selectedFiles: config.labels?.selectedFiles ?? ':count selected',
        uploadError: config.labels?.uploadError ?? 'Could not send the message.',
        copyError: config.labels?.copyError ?? 'Could not copy the message.',
        openAttachment: config.labels?.openAttachment ?? 'Open attachment',
        downloadAttachment: config.labels?.downloadAttachment ?? 'Download file',
        removeAttachment: config.labels?.removeAttachment ?? 'Remove attachment',
        read: config.labels?.read ?? 'Read',
        online: config.labels?.online ?? 'Online',
        typing: config.labels?.typing ?? 'Typing...',
        typingIndicator: config.labels?.typingIndicator ?? ':name is typing...',
        lastSeen: config.labels?.lastSeen ?? 'Last seen :time',
        siteLastActive: config.labels?.siteLastActive ?? 'Last active on the site: :time',
        sending: config.labels?.sending ?? 'Sending...',
        sent: config.labels?.sent ?? 'Sent',
        uploading: config.labels?.uploading ?? 'Uploading...',
        failedToSend: config.labels?.failedToSend ?? 'Failed to send',
        unreadMessages: config.labels?.unreadMessages ?? 'New messages',
        loadOlderMessages: config.labels?.loadOlderMessages ?? 'Earlier messages',
        loadingOlderMessages: config.labels?.loadingOlderMessages ?? 'Loading...',
        ticketCopied: config.labels?.ticketCopied ?? 'Ticket copied.',
        today: config.labels?.today ?? 'Today',
        yesterday: config.labels?.yesterday ?? 'Yesterday',
        fileTooLarge: config.labels?.fileTooLarge ?? 'The file ":name" exceeds the allowed size of :size.',
        filesTooLargeTotal: config.labels?.filesTooLargeTotal ?? 'Selected files exceed the total upload limit of :size.',
        fileCountExceeded: config.labels?.fileCountExceeded ?? 'You can attach up to :count files.',
        imageProcessingError: config.labels?.imageProcessingError ?? 'The image could not be prepared for upload.',
        aiLabel: config.labels?.aiLabel ?? '',
        aiHelped: config.labels?.aiHelped ?? '',
        aiNeedAdmin: config.labels?.aiNeedAdmin ?? '',
        aiFeedbackPrompt: config.labels?.aiFeedbackPrompt ?? '',
    },
    echoChannel: null,
    echoConnection: null,
    echoConnectionBindings: null,
    realtimeReconnectTimer: null,
    realtimeReconnectAttempts: 0,
    channelSubscribed: false,
    presenceTimer: null,
    typingTimer: null,
    typingActive: false,
    realtimeConnected: false,
    presenceInFlight: false,
    destroying: false,
    filesProcessing: false,
    pendingMessageSequence: 0,
    unreadDividerMessageId: 0,
    unreadDividerPinned: false,
    unreadFrom: 0,
    atBottom: true,
    baseDocumentTitle: '',
    threadScrollFrame: null,
    inputResizeFrame: null,
    pressMenuTimer: null,
    ignoreWindowClickUntil: 0,
    now: Date.now(),
    clockTimer: null,
    visibilityChangeHandler: null,
    focusHandler: null,
    blurHandler: null,
    pageHideHandler: null,
    pageShowHandler: null,
    presenceClientId: '',
    draft: '',
    emojiPickerOpen: false,
    emojiOptions: [
        '😀', '😁', '😂', '😊', '😉', '😍', '😎',
        '🤔', '😅', '🙏', '👍', '👏', '🔥', '✨',
        '🎉', '🙌', '💡', '📎', '✅', '❤️', '🚀',
    ],
    contextMode: '',
    contextMessage: null,
    messageMenu: {
        open: false,
        mode: 'popover',
        x: 0,
        y: 0,
        message: null,
    },
    mediaModalOpen: false,
    activeAttachment: null,
    attachmentLoading: false,
    attachmentCache: new Map(),
    attachmentPendingRequests: new Map(),
    selectedFiles: [],
    submitting: false,
    closing: false,
    reopening: false,
    aiFeedbackSending: false,
    closeConfirmOpen: false,
    dragOverComposer: false,
    layoutSyncFrame: null,
    layoutResizeObserver: null,
    layoutResizeHandler: null,
    error: '',
    init() {
        this.ticket = this.normalizeTicket(this.ticket);
        this.counterpart = this.normalizeParticipant(this.counterpart);
        this.presenceClientId = resolveSupportPresenceClientId();
        this.syncCounterpartFromTicket();
        this.messages = this.messages.map((message) => this.normalizeMessage(message));
        this.bindLayoutMetrics();
        this.syncLayoutMetrics();
        this.baseDocumentTitle = document.title;
        this.seedUnreadDivider();
        this.syncComposerInputHeight();
        this.connectRealtime();
        this.bindPresenceLifecycle();
        this.touchPresence(null, {
            active: this.isPresenceActive(),
            read: this.shouldMarkMessagesRead(),
        });
        this.startPresence();
        this.$nextTick(() => {
            this.warmAttachmentPreviews(this.messages);
        });
        this.clockTimer = window.setInterval(() => {
            this.now = Date.now();
        }, 3000);
    },
    destroy() {
        this.destroying = true;
        if (this.presenceTimer) {
            window.clearInterval(this.presenceTimer);
            this.presenceTimer = null;
        }
        if (this.typingTimer) {
            window.clearTimeout(this.typingTimer);
            this.typingTimer = null;
        }
        if (this.clockTimer) {
            window.clearInterval(this.clockTimer);
            this.clockTimer = null;
        }
        if (this.baseDocumentTitle) {
            document.title = this.baseDocumentTitle;
        }
        if (this.threadScrollFrame) {
            window.cancelAnimationFrame(this.threadScrollFrame);
            this.threadScrollFrame = null;
        }
        if (this.inputResizeFrame) {
            window.cancelAnimationFrame(this.inputResizeFrame);
            this.inputResizeFrame = null;
        }
        if (this.pressMenuTimer) {
            window.clearTimeout(this.pressMenuTimer);
            this.pressMenuTimer = null;
        }
        if (this.realtimeReconnectTimer) {
            window.clearTimeout(this.realtimeReconnectTimer);
            this.realtimeReconnectTimer = null;
        }
        if (this.layoutSyncFrame) {
            window.cancelAnimationFrame(this.layoutSyncFrame);
            this.layoutSyncFrame = null;
        }
        if (this.layoutResizeObserver) {
            this.layoutResizeObserver.disconnect();
            this.layoutResizeObserver = null;
        }
        if (this.layoutResizeHandler) {
            window.removeEventListener('resize', this.layoutResizeHandler);
            window.removeEventListener('orientationchange', this.layoutResizeHandler);
            this.layoutResizeHandler = null;
        }
        this.unbindPresenceLifecycle();
        this.leaveRealtimeChannel();
        this.unbindEchoConnection();
        this.closeEmojiPicker();
        this.clearAttachmentCache();
    },
    bindPresenceLifecycle() {
        this.unbindPresenceLifecycle();

        this.visibilityChangeHandler = () => {
            if (document.hidden) {
                this.clearTypingPresence();
                return;
            }

            this.touchPresence(null, {
                active: this.isPresenceActive(),
                read: this.shouldMarkMessagesRead(),
            });
        };
        this.focusHandler = () => {
            this.touchPresence(null, {
                active: this.isPresenceActive(),
                read: this.shouldMarkMessagesRead(),
            });
        };
        this.blurHandler = () => {
            this.clearTypingPresence();
        };
        this.pageHideHandler = () => this.handlePresenceExit(true);
        this.pageShowHandler = () => {
            this.touchPresence(null, {
                active: this.isPresenceActive(),
                read: this.shouldMarkMessagesRead(),
            });
        };

        document.addEventListener('visibilitychange', this.visibilityChangeHandler, { passive: true });
        window.addEventListener('focus', this.focusHandler, { passive: true });
        window.addEventListener('blur', this.blurHandler, { passive: true });
        window.addEventListener('pagehide', this.pageHideHandler, { passive: true });
        window.addEventListener('pageshow', this.pageShowHandler, { passive: true });
    },
    unbindPresenceLifecycle() {
        if (this.visibilityChangeHandler) {
            document.removeEventListener('visibilitychange', this.visibilityChangeHandler);
            this.visibilityChangeHandler = null;
        }

        if (this.focusHandler) {
            window.removeEventListener('focus', this.focusHandler);
            this.focusHandler = null;
        }

        if (this.blurHandler) {
            window.removeEventListener('blur', this.blurHandler);
            this.blurHandler = null;
        }

        if (this.pageHideHandler) {
            window.removeEventListener('pagehide', this.pageHideHandler);
            this.pageHideHandler = null;
        }

        if (this.pageShowHandler) {
            window.removeEventListener('pageshow', this.pageShowHandler);
            this.pageShowHandler = null;
        }
    },
    clearTypingPresence() {
        if (this.typingTimer) {
            window.clearTimeout(this.typingTimer);
            this.typingTimer = null;
        }

        if (!this.typingActive) {
            return;
        }

        this.typingActive = false;
        this.touchPresence(false, {
            active: true,
            read: false,
            force: true,
        });
    },
    handlePresenceExit(keepalive = false) {
        if (this.typingTimer) {
            window.clearTimeout(this.typingTimer);
            this.typingTimer = null;
        }

        this.typingActive = false;
        this.touchPresence(false, {
            active: false,
            read: false,
            keepalive,
            force: true,
        });
    },
    bindLayoutMetrics() {
        const root = this.$refs.layoutRoot instanceof HTMLElement ? this.$refs.layoutRoot : null;

        if (!root) {
            return;
        }

        this.layoutResizeHandler = () => {
            this.syncLayoutMetrics();
            this.syncComposerInputHeight();
        };
        window.addEventListener('resize', this.layoutResizeHandler, { passive: true });
        window.addEventListener('orientationchange', this.layoutResizeHandler, { passive: true });

        if (typeof ResizeObserver === 'function') {
            this.layoutResizeObserver = new ResizeObserver(() => this.syncLayoutMetrics());
            this.layoutResizeObserver.observe(root);
        }
    },
    syncLayoutMetrics() {
        if (this.layoutSyncFrame) {
            window.cancelAnimationFrame(this.layoutSyncFrame);
        }

        this.layoutSyncFrame = window.requestAnimationFrame(() => {
            this.layoutSyncFrame = null;

            const root = this.$refs.layoutRoot instanceof HTMLElement ? this.$refs.layoutRoot : null;
            const card = this.$refs.chatCard instanceof HTMLElement ? this.$refs.chatCard : null;
            const target = card || root;

            if (!root || !target) {
                return;
            }

            const width = Math.max(320, Math.round(target.clientWidth || window.innerWidth || 320));
            const sideGap = width >= 1440
                ? 96
                : width >= 1200
                    ? 72
                    : width >= 1024
                        ? 56
                        : width >= 768
                            ? 28
                            : 12;
            const railMax = width >= 1440 ? 900 : width >= 1200 ? 860 : width >= 1024 ? 820 : width;
            const railWidth = Math.max(280, Math.min(railMax, width - (sideGap * 2)));
            const bubbleMax = width >= 1280
                ? 440
                : width >= 1024
                    ? 400
                    : width >= 768
                        ? 360
                        : Math.max(220, Math.floor(railWidth * 0.84));
            const compactBubbleMax = Math.min(bubbleMax, Math.max(220, Math.floor(railWidth * (width >= 768 ? 0.6 : 0.84))));

            root.style.setProperty('--support-chat-side-gap', `${sideGap}px`);
            root.style.setProperty('--support-chat-rail-width', `${railWidth}px`);
            root.style.setProperty('--support-chat-bubble-max', `${compactBubbleMax}px`);
        });
    },
    async connectRealtime(force = false) {
        if (!this.channelName) {
            return;
        }

        if (force) {
            this.leaveRealtimeChannel();
        } else if (this.echoChannel) {
            return;
        }

        const echo = window.Echo || (typeof window.ensureEcho === 'function' ? await window.ensureEcho() : null);

        if (!echo || this.echoChannel || !this.channelName) {
            return;
        }

        this.bindEchoConnection(echo);
        this.echoChannel = echo.private(this.channelName);
        this.channelSubscribed = false;
        if (typeof this.echoChannel?.subscribed === 'function') {
            this.echoChannel.subscribed(() => {
                this.channelSubscribed = true;
                this.realtimeReconnectAttempts = 0;
                this.setRealtimeConnected(true);
            });
        }
        if (typeof this.echoChannel?.error === 'function') {
            this.echoChannel.error(() => {
                this.channelSubscribed = false;
                this.setRealtimeConnected(false);
                this.scheduleRealtimeReconnect();
            });
        }
        if (typeof this.echoChannel?.listenToAll === 'function') {
            this.echoChannel.listenToAll((eventName, payload) => this.handleRealtimeEvent(eventName, payload));

            return;
        }

        this.echoChannel.listen('.support.message.created', (payload) => this.handleRealtimeEvent('.support.message.created', payload));
        this.echoChannel.listen('.support.message.updated', (payload) => this.handleRealtimeEvent('.support.message.updated', payload));
        this.echoChannel.listen('.support.ticket.updated', (payload) => this.handleRealtimeEvent('.support.ticket.updated', payload));
        this.echoChannel.listen('.support.participant.updated', (payload) => this.handleRealtimeEvent('.support.participant.updated', payload));
    },
    startPresence() {
        if (this.presenceTimer || !this.urls.presence) {
            return;
        }

        this.presenceTimer = window.setInterval(() => {
            if (this.isPresenceActive()) {
                this.touchPresence(null, {
                    active: true,
                    read: this.shouldMarkMessagesRead(),
                });
            }
        }, 10000);
    },
    setRealtimeConnected(connected) {
        this.realtimeConnected = Boolean(connected);

        if (this.destroying) {
            return;
        }
    },
    // Backoff, not a fixed 500ms: a subscription that keeps failing - a ticket the
    // viewer lost access to, a session that changed - re-authorized twice a second
    // for as long as the tab stayed open, and /broadcasting/auth is throttled per
    // user, so one dead channel exhausted the bucket for the notification channel
    // too.
    scheduleRealtimeReconnect(delay = 500) {
        if (this.destroying || this.realtimeReconnectTimer) {
            return;
        }

        const base = Math.max(0, Number(delay || 0));
        const backoff = Math.min(base * (2 ** this.realtimeReconnectAttempts), 60000);

        this.realtimeReconnectAttempts = Math.min(this.realtimeReconnectAttempts + 1, 8);

        this.realtimeReconnectTimer = window.setTimeout(() => {
            this.realtimeReconnectTimer = null;

            if (!this.channelSubscribed) {
                this.connectRealtime(true);
            }
        }, backoff);
    },
    leaveRealtimeChannel() {
        if (window.Echo && this.channelName) {
            window.Echo.leave(this.channelName);
        }

        this.echoChannel = null;
        this.channelSubscribed = false;
    },
    bindEchoConnection(echo) {
        const connection = echo?.connector?.pusher?.connection;

        if (!connection || this.echoConnection === connection || typeof connection.bind !== 'function') {
            return;
        }

        this.unbindEchoConnection();
        this.echoConnection = connection;

        const setConnected = (connected) => {
            this.setRealtimeConnected(connected);
        };

        const bindings = {
            connected: () => setConnected(true),
            state_change: (states) => {
                const connected = String(states?.current || '') === 'connected';

                setConnected(connected);

                if (connected && !this.channelSubscribed) {
                    this.scheduleRealtimeReconnect(1000);
                }
            },
            unavailable: () => setConnected(false),
            disconnected: () => setConnected(false),
            error: () => setConnected(false),
        };

        Object.entries(bindings).forEach(([eventName, callback]) => {
            connection.bind(eventName, callback);
        });

        this.echoConnectionBindings = bindings;

        this.setRealtimeConnected(connection.state === 'connected');
    },
    unbindEchoConnection() {
        const connection = this.echoConnection;

        if (!connection || typeof connection.unbind !== 'function' || !this.echoConnectionBindings) {
            this.echoConnection = null;
            this.echoConnectionBindings = null;
            return;
        }

        Object.entries(this.echoConnectionBindings).forEach(([eventName, callback]) => {
            connection.unbind(eventName, callback);
        });

        this.echoConnection = null;
        this.echoConnectionBindings = null;
        this.setRealtimeConnected(false);
    },
    async touchPresence(typing = null, options = {}) {
        if (!this.urls.presence || (this.presenceInFlight && !options.force) || this.submitting) {
            return;
        }

        const payload = {};

        if (typeof typing === 'boolean') {
            payload.typing = typing;
        }

        if (this.presenceClientId) {
            payload.client_id = this.presenceClientId;
        }

        if (typeof options.read === 'boolean') {
            payload.read = options.read;
        }

        if (typeof options.active === 'boolean') {
            payload.active = options.active;
        }

        const requestOptions = {
            method: 'POST',
            credentials: 'same-origin',
            headers: Object.keys(payload).length > 0 ? this.headers(true) : this.headers(),
            keepalive: Boolean(options.keepalive),
        };

        if (Object.keys(payload).length > 0) {
            requestOptions.body = JSON.stringify(payload);
        }

        if (options.keepalive && typeof navigator.sendBeacon === 'function') {
            try {
                const beaconPayload = new FormData();
                const csrfToken = this.csrfToken();

                if (csrfToken) {
                    beaconPayload.append('_token', csrfToken);
                }

                Object.entries(payload).forEach(([key, value]) => {
                    if (value === null || value === undefined) {
                        return;
                    }

                    beaconPayload.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
                });

                const sent = navigator.sendBeacon(this.urls.presence, beaconPayload);

                if (sent) {
                    return;
                }
            } catch (_) {
                // Fall back to fetch keepalive below.
            }
        }

        this.presenceInFlight = true;

        try {
            await fetch(this.urls.presence, requestOptions);
        } catch (error) {
            // Presence is best-effort; chat sending and realtime should not depend on it.
        } finally {
            this.presenceInFlight = false;
        }
    },
    isPresenceActive() {
        return !this.destroying;
    },
    shouldMarkMessagesRead() {
        const visible = document.visibilityState !== 'hidden';
        const focused = typeof document.hasFocus !== 'function' || document.hasFocus();

        return !this.destroying && visible && focused;
    },
    handleRealtimeEvent(eventName, payload) {
        const normalizedEvent = this.normalizeRealtimeEventName(eventName);
        const normalizedPayload = this.normalizeRealtimePayload(payload);

        switch (normalizedEvent) {
            case '.support.message.created':
                this.applyMessageCreated(normalizedPayload);
                return;
            case '.support.message.updated':
                this.applyMessageUpdated(normalizedPayload);
                return;
            case '.support.ticket.updated':
                this.applyTicketUpdated(normalizedPayload);
                return;
            case '.support.participant.updated':
                this.applyParticipantUpdated(normalizedPayload);
                return;
            default:
                return;
        }
    },
    normalizeRealtimeEventName(eventName) {
        const value = String(eventName || '').trim();

        if (!value) {
            return '';
        }

        return value.startsWith('.') ? value : `.${value}`;
    },
    normalizeRealtimePayload(payload) {
        if (typeof payload === 'string') {
            try {
                return JSON.parse(payload);
            } catch (error) {
                return null;
            }
        }

        return payload && typeof payload === 'object' ? payload : null;
    },
    applyMessageCreated(payload) {
        if (!payload || typeof payload !== 'object' || !payload.message) {
            return;
        }

        const nextMessage = this.normalizeMessage(payload.message);
        const wasNearBottom = this.isNearBottom();

        this.addMessage(payload.message, {
            scroll: nextMessage.isOwn || wasNearBottom,
        });
        this.applyTicketUpdated(payload);

        if (nextMessage.isOwn || wasNearBottom) {
            if (nextMessage.isOwn) {
                this.dismissUnreadDivider();
            } else {
                this.clearUnreadDivider();
            }

            this.touchPresence(null, {
                active: this.isPresenceActive(),
                read: !nextMessage.isOwn && this.shouldMarkMessagesRead(),
            });
            return;
        }

        if (!this.unreadDividerMessageId) {
            this.unreadDividerMessageId = Number(nextMessage.id ?? 0);
        }

        if (!this.unreadFrom) {
            this.unreadFrom = Number(nextMessage.id ?? 0);
        }

        this.atBottom = false;
        this.syncDocumentTitle();
    },
    applyMessageUpdated(payload) {
        if (!payload || typeof payload !== 'object' || !payload.message) {
            return;
        }

        this.updateMessageInList(payload.message);
        this.applyTicketUpdated(payload);
    },
    applyTicketUpdated(payload) {
        if (!payload || typeof payload !== 'object' || !payload.ticket) {
            return;
        }

        this.ticket = this.normalizeTicket({
            ...this.ticket,
            ...payload.ticket,
        });
        this.messages = this.messages.map((message) => this.normalizeMessage(message));
        this.syncCounterpartFromTicket();

        this.canReply = Boolean(this.ticket.canReply);

        if (!this.canReply) {
            this.resetComposerState();
            return;
        }

        this.$nextTick(() => {
            this.syncLayoutMetrics();
            this.syncComposerInputHeight();
        });
    },
    applyParticipantUpdated(payload) {
        if (!payload || typeof payload !== 'object' || !payload.participant) {
            return;
        }

        const participant = this.normalizeParticipant(payload.participant);

        if (!participant || (participant.ref !== '' && participant.ref === this.currentUserRef)) {
            return;
        }

        const wasTyping = Boolean(this.counterpart?.typingUntilMs && this.counterpart.typingUntilMs > this.now);
        this.counterpart = participant;

        if (!wasTyping && this.showTypingIndicator() && this.isNearBottom()) {
            this.scrollToBottom();
        }
    },
    normalizeTicket(ticket) {
        if (!ticket || typeof ticket !== 'object') {
            return {};
        }

        return {
            ...ticket,
            assignedAdmin: this.normalizeParticipant(ticket.assignedAdmin),
        };
    },
    normalizeParticipant(participant) {
        if (!participant || typeof participant !== 'object') {
            return null;
        }

        return {
            ...participant,
            ref: typeof participant.ref === 'string' ? participant.ref : '',
            presenceVisible: participant.presenceVisible !== false,
            isVerified: Boolean(participant.isVerified),
            lastReadMessageId: Number(participant.lastReadMessageId ?? 0),
            onlineUntilMs: participant.onlineUntil ? Date.parse(participant.onlineUntil) : 0,
            typingUntilMs: participant.typingUntil ? Date.parse(participant.typingUntil) : 0,
            lastSeenAtMs: participant.lastSeenAt ? Date.parse(participant.lastSeenAt) : 0,
            lastSeenAtHuman: typeof participant.lastSeenAtHuman === 'string' ? participant.lastSeenAtHuman : '',
            lastSeenAtFull: typeof participant.lastSeenAtFull === 'string' ? participant.lastSeenAtFull : '',
            siteLastActiveAtFull: typeof participant.siteLastActiveAtFull === 'string' ? participant.siteLastActiveAtFull : '',
        };
    },
    syncCounterpartFromTicket() {
        if (this.showCounterpartPresence) {
            return;
        }

        const assignedAdmin = this.normalizeParticipant(this.ticket?.assignedAdmin);

        if (!assignedAdmin || assignedAdmin.ref === '') {
            this.counterpart = null;
            return;
        }

        this.counterpart = {
            ...assignedAdmin,
            presenceVisible: false,
            online: false,
            typing: false,
            onlineUntilMs: 0,
            typingUntilMs: 0,
            lastSeenAtMs: 0,
            lastReadMessageId: 0,
            lastSeenAtHuman: '',
            lastSeenAtFull: '',
            siteLastActiveAtFull: '',
        };
    },
    replaceMessages(messages) {
        const serverMessages = Array.isArray(messages)
            ? messages.map((message) => this.normalizeMessage(message))
            : [];
        const retainedMessages = this.messages.filter((message) => {
            if (!message || (!message.isPending && !message.isFailed)) {
                return false;
            }

            return this.findServerMessageMatch(serverMessages, message) === -1;
        });
        const nextMessages = [...serverMessages, ...retainedMessages];
        const previousLastId = Number(this.messages.at(-1)?.id ?? 0);
        const nextLastId = Number(nextMessages.at(-1)?.id ?? 0);
        const previousCount = this.messages.length;
        const wasNearBottom = this.isNearBottom();

        this.messages = nextMessages;
        this.warmAttachmentPreviews(nextMessages);

        if (wasNearBottom && (previousLastId !== nextLastId || previousCount !== nextMessages.length)) {
            this.scrollToBottom();
        }
    },
    addMessage(message, { scroll = true } = {}) {
        const nextMessage = this.normalizeMessage(message);

        if (!nextMessage.id) {
            return;
        }

        const pendingMatch = this.findPendingMessageIndex(nextMessage);

        if (pendingMatch >= 0) {
            this.replacePendingMessageAtIndex(pendingMatch, nextMessage);
            return;
        }

        if (this.messages.some((item) => item.id === nextMessage.id)) {
            return;
        }

        this.messages = [...this.messages, nextMessage];
        this.warmAttachmentPreviews([nextMessage]);
        if (scroll) {
            this.scrollToBottom();
        }
    },
    updateMessageInList(message) {
        const nextMessage = this.normalizeMessage(message);

        if (!nextMessage.id) {
            return;
        }

        const pendingMatch = this.findPendingMessageIndex(nextMessage);

        if (pendingMatch >= 0) {
            this.replacePendingMessageAtIndex(pendingMatch, nextMessage);
            this.refreshReplyPreviews(nextMessage);
            return;
        }

        let replaced = false;
        this.messages = this.messages.map((item) => {
            if (item.id !== nextMessage.id) {
                return item;
            }

            replaced = true;
            const previousAttachments = Array.isArray(item?.attachments) ? item.attachments : [];
            const nextKeys = new Set((Array.isArray(nextMessage?.attachments) ? nextMessage.attachments : [])
                .map((attachment) => this.attachmentCacheKey(attachment))
                .filter((key) => key !== ''));
            const removedAttachments = previousAttachments.filter((attachment) => {
                const key = this.attachmentCacheKey(attachment);

                return key !== '' && !nextKeys.has(key);
            });

            this.purgeAttachmentCacheEntries(removedAttachments);

            return {
                ...item,
                ...nextMessage,
            };
        });

        if (!replaced) {
            this.messages = [...this.messages, nextMessage];
        }

        this.warmAttachmentPreviews([nextMessage]);
        this.refreshReplyPreviews(nextMessage);
    },
    normalizeMessage(message) {
        const senderRef = typeof message?.senderRef === 'string' ? message.senderRef : '';
        const isOwn = senderRef !== '' && senderRef === this.currentUserRef;
        const isDeleted = Boolean(message?.isDeleted);
        const rawId = Number(message?.id ?? 0);
        const id = Number.isFinite(rawId) ? rawId : 0;
        const isPending = Boolean(message?.isPending);
        const isFailed = Boolean(message?.isFailed);
        const uploadProgress = Math.max(0, Math.min(100, Number(message?.uploadProgress ?? 0)));
        const attachments = Array.isArray(message?.attachments)
            ? message.attachments.map((attachment) => ({
                ...attachment,
                resolvedUrl: typeof attachment?.resolvedUrl === 'string' && attachment.resolvedUrl.trim() !== ''
                    ? attachment.resolvedUrl
                    : this.cachedAttachmentUrl(attachment),
            }))
            : [];

        return {
            ...message,
            id,
            senderRef,
            isOwn,
            isDeleted,
            isPending,
            isFailed,
            uploadProgress,
            message: isDeleted ? this.labels.messageDeleted : (message?.message ?? ''),
            canEdit: this.messageCanEditLocally(message, { isOwn, isDeleted, isPending, isFailed }),
            canDelete: this.messageCanDeleteLocally(message, { isOwn, isDeleted, isPending, isFailed }),
            attachments,
            replyTo: message?.replyTo && typeof message.replyTo === 'object' ? message.replyTo : null,
            senderAvatarUrl: typeof message?.senderAvatarUrl === 'string' ? message.senderAvatarUrl : '',
            senderIsVerified: Boolean(message?.senderIsVerified),
            createdAtMs: message?.createdAt ? (Date.parse(message.createdAt) || 0) : 0,
        };
    },
    messageCanDeleteLocally(message, state = {}) {
        if (!message) {
            return false;
        }

        const isOwn = Boolean(state.isOwn ?? (String(message?.senderRef || '') !== '' && String(message?.senderRef) === this.currentUserRef));
        const isDeleted = Boolean(state.isDeleted ?? message?.isDeleted);
        const isPending = Boolean(state.isPending ?? message?.isPending);
        const isFailed = Boolean(state.isFailed ?? message?.isFailed);

        if (!isOwn || isDeleted || isPending || isFailed) {
            return false;
        }

        return !this.isMessageActionsReadOnly();
    },
    messageCanEditLocally(message, state = {}) {
        if (!this.messageCanDeleteLocally(message, state)) {
            return false;
        }

        // An edit carries the body alone, so an attachment-only message has nothing
        // to send; offering it would post the empty body the endpoint refuses. The same
        // fallback setEdit() uses: the broadcast copy blanks rawMessage for every viewer.
        return String(message?.rawMessage || message?.message || '').trim() !== '';
    },
    isMessageActionsReadOnly() {
        return Boolean(this.ticket?.isClosed) && !this.canManageMessages;
    },
    isGroupedWithPrevious(index) {
        if (index < 1) {
            return false;
        }

        return this.canGroupMessages(this.messages[index - 1], this.messages[index]);
    },
    isGroupedWithNext(index) {
        if (index < 0 || index >= this.messages.length - 1) {
            return false;
        }

        return this.canGroupMessages(this.messages[index], this.messages[index + 1]);
    },
    canGroupMessages(previousMessage, nextMessage) {
        if (!previousMessage || !nextMessage) {
            return false;
        }

        if (previousMessage.createdDateKey !== nextMessage.createdDateKey) {
            return false;
        }

        if (Boolean(previousMessage.isOwn) !== Boolean(nextMessage.isOwn)) {
            return false;
        }

        if (String(previousMessage.senderRef || '') !== String(nextMessage.senderRef || '')) {
            return false;
        }

        if (String(previousMessage.senderRole || '') !== String(nextMessage.senderRole || '')) {
            return false;
        }

        if (previousMessage.isPending || previousMessage.isFailed || nextMessage.isPending || nextMessage.isFailed) {
            return false;
        }

        const previousCreatedAt = Number(previousMessage.createdAtMs ?? 0);
        const nextCreatedAt = Number(nextMessage.createdAtMs ?? 0);

        if (previousCreatedAt < 1 || nextCreatedAt < 1) {
            return false;
        }

        return Math.abs(nextCreatedAt - previousCreatedAt) <= 5 * 60 * 1000;
    },
    shouldShowUnreadDivider(index) {
        const message = this.messages[index];

        return Number(message?.id ?? 0) > 0
            && Number(this.unreadDividerMessageId ?? 0) === Number(message?.id ?? 0);
    },
    clearUnreadDivider() {
        this.unreadFrom = 0;

        // A divider seeded on load is the record of where the last visit ended, so it
        // outlives the scroll that reaches it; only the reader dismisses it.
        if (! this.unreadDividerPinned) {
            this.unreadDividerMessageId = 0;
        }

        this.syncDocumentTitle();
    },
    dismissUnreadDivider() {
        this.unreadDividerPinned = false;
        this.clearUnreadDivider();
    },
    messageCalendarKey(message) {
        const createdAtMs = Number(message?.createdAtMs ?? 0);

        if (createdAtMs > 0) {
            return new Intl.DateTimeFormat('sv-SE').format(new Date(createdAtMs));
        }

        return String(message?.createdDateKey || '');
    },
    dateSeparatorLabel(message) {
        const createdAtMs = Number(message?.createdAtMs ?? 0);

        if (createdAtMs < 1) {
            return String(message?.createdDateLabel || '');
        }

        const messageDate = new Date(createdAtMs);
        const today = new Date(this.now);
        const startOfToday = new Date(today.getFullYear(), today.getMonth(), today.getDate());
        const startOfMessageDay = new Date(messageDate.getFullYear(), messageDate.getMonth(), messageDate.getDate());
        const dayDiff = Math.round((startOfToday - startOfMessageDay) / 86400000);

        if (dayDiff === 0) {
            return this.labels.today;
        }

        if (dayDiff === 1) {
            return this.labels.yesterday;
        }

        return new Intl.DateTimeFormat(document.documentElement?.lang || undefined, {
            month: 'long',
            day: 'numeric',
        }).format(messageDate);
    },
    messageRowClass(index) {
        return this.isGroupedWithPrevious(index) ? 'mt-1' : 'mt-3.5 sm:mt-4';
    },
    messageBubbleVariantClass(message) {
        return message?.isOwn
            ? 'support-message-bubble--own text-white'
            : 'support-message-bubble--incoming text-gray-800 dark:text-gray-100';
    },
    messageBubbleStateClass(message) {
        if (message?.isFailed) {
            return 'support-message-bubble--failed';
        }

        if (message?.isPending) {
            return 'support-message-bubble--pending';
        }

        return '';
    },
    messageBubbleShapeClass(index) {
        const message = this.messages[index];
        const groupedWithPrevious = this.isGroupedWithPrevious(index);
        const groupedWithNext = this.isGroupedWithNext(index);

        if (!message) {
            return '';
        }

        if (message.isOwn) {
            if (groupedWithPrevious && groupedWithNext) {
                return 'rounded-[1.5rem] rounded-tr-[1rem] rounded-br-[1rem]';
            }

            if (groupedWithPrevious) {
                return 'rounded-[1.5rem] rounded-tr-[1rem] rounded-br-[0.625rem]';
            }

            if (groupedWithNext) {
                return 'rounded-[1.5rem] rounded-tr-[1.5rem] rounded-br-[1rem]';
            }

            return 'rounded-[1.5rem] rounded-br-[0.625rem]';
        }

        if (groupedWithPrevious && groupedWithNext) {
            return 'rounded-[1.5rem] rounded-tl-[1rem] rounded-bl-[1rem]';
        }

        if (groupedWithPrevious) {
            return 'rounded-[1.5rem] rounded-tl-[1rem] rounded-bl-[0.625rem]';
        }

        if (groupedWithNext) {
            return 'rounded-[1.5rem] rounded-tl-[1.5rem] rounded-bl-[1rem]';
        }

        return 'rounded-[1.5rem] rounded-bl-[0.625rem]';
    },
    messageFooterClass(message) {
        return message?.isOwn
            ? 'support-message-meta--own'
            : 'support-message-meta--incoming';
    },
    messageFooterLayoutClass(message) {
        return this.messageCanInlineMeta(message)
            ? 'support-message-meta--inline'
            : 'support-message-meta--stack';
    },
    messageCanInlineMeta(message) {
        const text = String(message?.message || '').trim();

        return !message?.replyTo
            && !message?.isDeleted
            && Number(message?.attachments?.length ?? 0) === 0
            && text !== ''
            && !text.includes('\n')
            && text.length <= 40;
    },
    replyPreviewClass(message) {
        return message?.isOwn
            ? 'border-white/55 bg-white/14 text-white hover:bg-white/22'
            : 'border-brand-400/60 bg-gray-50/90 text-gray-600 hover:bg-brand-50 dark:bg-white/6 dark:text-gray-300 dark:hover:bg-white/10';
    },
    canCopyMessage(message) {
        return !message?.isDeleted && String(message?.rawMessage || message?.message || '').trim() !== '';
    },
    messageHasActions(message) {
        if (!message || message.isDeleted || message.isPending || message.isFailed) {
            return false;
        }

        return this.canCopyMessage(message)
            || Boolean(this.canReply)
            || Boolean(message.canEdit)
            || Boolean(message.canDelete);
    },
    refreshReplyPreviews(message) {
        this.messages = this.messages.map((item) => {
            if (!item.replyTo || Number(item.replyTo.id) !== Number(message.id)) {
                return item;
            }

            return {
                ...item,
                replyTo: {
                    ...item.replyTo,
                    message: message.isDeleted ? (message.message || '') : this.snippet(message.rawMessage || message.message || '', 140),
                    isDeleted: Boolean(message.isDeleted),
                },
            };
        });
    },
    nextPendingMessageId() {
        this.pendingMessageSequence += 1;

        return this.pendingMessageSequence * -1;
    },
    buildOptimisticMessage(messageText, selectedFiles, replyTo = null) {
        const name = String(this.currentUser?.name || '').trim() || 'You';
        const avatarUrl = typeof this.currentUser?.avatarUrl === 'string' ? this.currentUser.avatarUrl : '';
        const isVerified = Boolean(this.currentUser?.isVerified);

        return this.normalizeMessage({
            id: this.nextPendingMessageId(),
            senderRef: this.currentUserRef,
            senderRole: 'user',
            senderName: name,
            isOwn: true,
            message: messageText,
            rawMessage: messageText,
            replyTo,
            isDeleted: false,
            canEdit: false,
            canDelete: false,
            createdAt: new Date().toISOString(),
            createdAtHuman: '',
            createdAtFull: '',
            createdAtTime: new Intl.DateTimeFormat([], { hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date()),
            createdDateKey: new Intl.DateTimeFormat('sv-SE').format(new Date()),
            createdDateLabel: '',
            senderUsername: null,
            senderIsVerified: isVerified,
            senderAvatarUrl: avatarUrl,
            isPending: true,
            isFailed: false,
            uploadProgress: selectedFiles.length > 0 ? 0 : 100,
            attachments: selectedFiles.map((entry, index) => ({
                id: `pending-${index}`,
                uuid: `pending-${index}`,
                name: entry.name,
                mimeType: entry.type || 'application/octet-stream',
                size: entry.size,
                sizeLabel: this.fileSize(entry.size),
                url: (entry.file instanceof File && String(entry.type || entry.file.type || '').startsWith('image/'))
                    ? URL.createObjectURL(entry.file)
                    : (entry.previewUrl || ''),
            })),
        });
    },
    insertPendingMessage(message) {
        const nextMessage = this.normalizeMessage(message);
        this.messages = [...this.messages, nextMessage];
        this.scrollToBottom();

        return nextMessage.id;
    },
    setPendingMessageProgress(messageId, progress) {
        const normalizedProgress = Math.max(0, Math.min(100, Number(progress || 0)));

        this.messages = this.messages.map((item) => (
            item.id === messageId
                ? { ...item, uploadProgress: normalizedProgress, isPending: true, isFailed: false }
                : item
        ));
    },
    markPendingMessageFailed(messageId) {
        this.messages = this.messages.map((item) => (
            item.id === messageId
                ? { ...item, isPending: false, isFailed: true, uploadProgress: 0 }
                : item
        ));
    },
    replacePendingMessageAtIndex(index, nextMessage) {
        const wasNearBottom = this.isNearBottom();
        const messages = [...this.messages];
        this.revokeMessageAttachmentUrls(messages[index]);
        messages[index] = nextMessage;
        this.messages = messages;

        if (wasNearBottom) {
            this.scrollToBottom();
        }
    },
    replacePendingMessage(messageId, serverMessage) {
        const nextMessage = this.normalizeMessage(serverMessage);
        const index = this.messages.findIndex((item) => item.id === messageId);

        if (index >= 0) {
            this.replacePendingMessageAtIndex(index, nextMessage);
            this.refreshReplyPreviews(nextMessage);
            return true;
        }

        return false;
    },
    findPendingMessageIndex(serverMessage) {
        return this.messages.findIndex((item) => {
            if ((!item?.isPending && !item?.isFailed) || !item?.isOwn) {
                return false;
            }

            return this.messagesMatch(item, serverMessage);
        });
    },
    findServerMessageMatch(messages, localMessage) {
        if (!Array.isArray(messages) || !localMessage) {
            return -1;
        }

        return messages.findIndex((item) => this.messagesMatch(localMessage, item));
    },
    messagesMatch(firstMessage, secondMessage) {
        if (!firstMessage || !secondMessage) {
            return false;
        }

        const firstId = Number(firstMessage.id ?? 0);
        const secondId = Number(secondMessage.id ?? 0);

        if (firstId > 0 && secondId > 0 && firstId === secondId) {
            return true;
        }

        const firstSenderRef = String(firstMessage.senderRef || '');
        const secondSenderRef = String(secondMessage.senderRef || '');

        if (firstSenderRef !== '' && secondSenderRef !== '' && firstSenderRef !== secondSenderRef) {
            return false;
        }

        const sameReply = Number(firstMessage.replyTo?.id ?? 0) === Number(secondMessage.replyTo?.id ?? 0);
        const sameText = String(firstMessage.rawMessage || firstMessage.message || '').trim() === String(secondMessage.rawMessage || secondMessage.message || '').trim();
        const sameAttachmentCount = Number(firstMessage.attachments?.length ?? 0) === Number(secondMessage.attachments?.length ?? 0);

        return sameReply && sameText && sameAttachmentCount;
    },
    csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    },
    headers(json = false) {
        const headers = {
            Accept: 'application/json',
            'X-CSRF-TOKEN': this.csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };

        if (json) {
            headers['Content-Type'] = 'application/json';
        }

        return headers;
    },
    async requestWithUploadProgress(url, body, onProgress = null) {
        if (!url) {
            throw new Error(this.labels.uploadError);
        }

        const headers = this.headers();

        const { response, payload } = await new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            const emitProgress = typeof onProgress === 'function'
                ? (progressEvent) => onProgress(progressEvent)
                : null;

            if (emitProgress && xhr.upload) {
                xhr.upload.addEventListener('loadstart', () => {
                    emitProgress({
                        lengthComputable: false,
                        loaded: 0,
                        total: 0,
                    });
                });
                xhr.upload.addEventListener('progress', emitProgress);
            }

            xhr.addEventListener('load', () => {
                let nextPayload = {};

                try {
                    nextPayload = xhr.responseText ? JSON.parse(xhr.responseText) : {};
                } catch (_) {
                    nextPayload = {};
                }

                resolve({
                    response: {
                        ok: xhr.status >= 200 && xhr.status < 300,
                        status: xhr.status,
                    },
                    payload: nextPayload,
                });
            });

            xhr.addEventListener('error', () => reject(new Error(this.labels.uploadError)));
            xhr.addEventListener('abort', () => reject(new Error(this.labels.uploadError)));

            xhr.open('POST', url, true);
            xhr.withCredentials = true;

            Object.entries(headers).forEach(([name, value]) => {
                if (value !== null && value !== undefined && value !== '') {
                    xhr.setRequestHeader(name, String(value));
                }
            });

            xhr.send(body);
        });

        if (!response.ok) {
            // The field error first, and never a 5xx body: the wrapper sentence hides which
            // rule refused the attachment, and a server fault is not text a sender can act on.
            const message = response.status >= 500
                ? this.labels.uploadError
                : firstPayloadError(payload) || payload?.message || this.labels.uploadError;

            if (isCsrfMismatch(response, payload)) {
                reloadForCsrfMismatch();
            }

            throw new Error(message);
        }

        return payload;
    },
    messageUrl(template, message) {
        const id = Number(message?.id ?? message ?? 0);

        return String(template || '').replace('__MESSAGE__', String(id));
    },
    shouldShowDateSeparator(index) {
        if (index <= 0) {
            return true;
        }

        return this.messageCalendarKey(this.messages[index]) !== this.messageCalendarKey(this.messages[index - 1]);
    },
    isMessageRead(message) {
        return this.showReadReceipts
            && Boolean(this.counterpart?.presenceVisible)
            && Boolean(message?.isOwn)
            && Number(message?.id ?? 0) > 0
            && Number(this.counterpart?.lastReadMessageId ?? 0) >= Number(message.id);
    },
    messageDeliveryState(message) {
        if (!message?.isOwn) {
            return '';
        }

        if (message.isFailed) {
            return 'failed';
        }

        if (message.isPending) {
            return 'pending';
        }

        return this.isMessageRead(message) ? 'read' : 'sent';
    },
    messageDeliveryLabel(message) {
        const state = this.messageDeliveryState(message);

        if (state === 'failed') {
            return this.labels.failedToSend;
        }

        if (state === 'pending') {
            const progress = Math.max(0, Math.min(100, Math.round(Number(message?.uploadProgress ?? 0))));
            const hasAttachments = Array.isArray(message?.attachments) && message.attachments.length > 0;

            if (hasAttachments && progress > 0 && progress < 100) {
                return `${progress}%`;
            }

            return this.labels.sending;
        }

        if (state === 'read') {
            return this.labels.read;
        }

        return this.labels.sent;
    },
    showUploadProgress(message) {
        return Boolean(
            message?.isPending
            && Array.isArray(message.attachments)
            && message.attachments.length > 0
            && Number(message.uploadProgress ?? 0) > 0
            && Number(message.uploadProgress ?? 0) < 100
        );
    },
    uploadProgressWidth(message) {
        return `${Math.max(8, Math.min(100, Number(message?.uploadProgress || 8)))}%`;
    },
    pendingMessageStatusText(message) {
        if (!message) {
            return '';
        }

        if (message.isFailed) {
            return this.labels.failedToSend;
        }

        const progress = Math.max(0, Math.min(100, Math.round(Number(message.uploadProgress ?? 0))));
        const hasAttachments = Array.isArray(message.attachments) && message.attachments.length > 0;

        if (message.isPending && hasAttachments && progress > 0 && progress < 100) {
            return `${progress}%`;
        }

        return '';
    },
    dispatchToast(type, message) {
        const text = String(message || '').trim();

        if (!text) {
            return;
        }

        window.dispatchEvent(new CustomEvent('toast', {
            detail: { type, message: text },
        }));
    },
    async copyText(value, successMessage = '') {
        const text = String(value || '').trim();

        if (!text) {
            return false;
        }

        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(text);
            } else {
                const input = document.createElement('textarea');
                input.value = text;
                input.setAttribute('readonly', 'readonly');
                input.style.position = 'fixed';
                input.style.left = '-9999px';
                document.body.appendChild(input);
                input.select();
                document.execCommand('copy');
                document.body.removeChild(input);
            }

            if (successMessage) {
                this.dispatchToast('success', successMessage);
            }

            return true;
        } catch (error) {
            this.dispatchToast('danger', this.labels.copyError);
            this.error = this.labels.copyError;

            return false;
        }
    },
    revokeMessageAttachmentUrls(message) {
        if (!message || !Array.isArray(message.attachments)) {
            return;
        }

        message.attachments.forEach((attachment) => {
            const url = String(attachment?.url || '');

            if (url.startsWith('blob:')) {
                URL.revokeObjectURL(url);
            }
        });
    },
    counterpartStatusText() {
        if (!this.showCounterpartPresence || !this.counterpart?.presenceVisible) {
            return '';
        }

        if (this.counterpart.typingUntilMs && this.counterpart.typingUntilMs > this.now) {
            return this.labels.typing;
        }

        if (this.counterpart.onlineUntilMs && this.counterpart.onlineUntilMs > this.now) {
            return this.labels.online;
        }

        const lastSeen = this.counterpart.lastSeenAtFull || this.counterpart.lastSeenAtHuman;

        if (lastSeen) {
            return this.labels.lastSeen.replace(':time', lastSeen);
        }

        return this.counterpartSiteActivityText();
    },
    counterpartSiteActivityText() {
        const time = String(this.counterpart?.siteLastActiveAtFull || '');

        return time === '' ? '' : this.labels.siteLastActive.replace(':time', time.replace(' ', '\u00a0'));
    },
    counterpartShowsSiteActivity() {
        const text = this.counterpartSiteActivityText();

        return text !== '' && this.counterpartStatusText() === text;
    },
    counterpartName() {
        return String(this.counterpart?.name || this.ticket?.subject || '').trim();
    },
    counterpartSubtitle() {
        return this.counterpartStatusText();
    },
    shouldShowCounterpartSubtitle() {
        return String(this.counterpartSubtitle() || '').trim() !== '';
    },
    hasCounterpartStatusDot() {
        return Boolean(
            this.counterpart?.typingUntilMs && this.counterpart.typingUntilMs > this.now
        ) || Boolean(
            this.counterpart?.onlineUntilMs && this.counterpart.onlineUntilMs > this.now
        );
    },
    counterpartStatusToneClass() {
        if (this.counterpart?.typingUntilMs && this.counterpart.typingUntilMs > this.now) {
            return 'bg-brand-500';
        }

        if (this.counterpart?.onlineUntilMs && this.counterpart.onlineUntilMs > this.now) {
            return 'bg-success-500';
        }

        return 'bg-gray-300 dark:bg-gray-600';
    },
    showTypingIndicator() {
        return this.showCounterpartPresence
            && Boolean(this.counterpart?.presenceVisible)
            && Boolean(this.counterpart?.typingUntilMs)
            && Number(this.counterpart.typingUntilMs) > this.now;
    },
    initials(value) {
        const name = String(value || '').trim();

        if (!name) {
            return '?';
        }

        return name
            .split(/\s+/)
            .slice(0, 2)
            .map((part) => part.charAt(0).toUpperCase())
            .join('');
    },
    handleComposerInput() {
        this.syncComposerInputHeight();
        this.handleTyping();
    },
    handleComposerFocus() {
        window.requestAnimationFrame(() => {
            this.scrollToBottom();
            this.touchPresence(null, {
                active: this.isPresenceActive(),
                read: this.shouldMarkMessagesRead(),
            });
        });
    },
    async handleComposerPaste(event) {
        const files = supportFilesFromTransfer(event?.clipboardData);

        if (files.length === 0 || !this.canReply) {
            return;
        }

        event.preventDefault();
        await this.ingestSelectedFiles(files, { append: true });
    },
    handleComposerDragOver(event) {
        const files = supportFilesFromTransfer(event?.dataTransfer);

        if (!this.canReply || files.length === 0) {
            return;
        }

        event.preventDefault();
        this.dragOverComposer = true;
    },
    handleComposerDragLeave(event) {
        if (!(event?.currentTarget instanceof HTMLElement)) {
            this.dragOverComposer = false;
            return;
        }

        const relatedTarget = event.relatedTarget instanceof Node ? event.relatedTarget : null;

        if (relatedTarget && event.currentTarget.contains(relatedTarget)) {
            return;
        }

        this.dragOverComposer = false;
    },
    async handleComposerDrop(event) {
        const files = supportFilesFromTransfer(event?.dataTransfer);
        this.dragOverComposer = false;

        if (!this.canReply || files.length === 0) {
            return;
        }

        event.preventDefault();
        await this.ingestSelectedFiles(files, { append: true });
    },
    handleTyping() {
        if (!this.urls.presence || document.hidden) {
            return;
        }

        if (!this.typingActive) {
            this.typingActive = true;
            this.touchPresence(true, {
                active: this.isPresenceActive(),
                read: false,
            });
        }

        if (this.typingTimer) {
            window.clearTimeout(this.typingTimer);
        }

        this.typingTimer = window.setTimeout(() => {
            this.typingActive = false;
            this.touchPresence(false, {
                active: this.isPresenceActive(),
                read: false,
            });
        }, 2500);
    },
    toggleEmojiPicker() {
        this.closeMessageMenu();
        this.closeCannedReplies();
        this.emojiPickerOpen = !this.emojiPickerOpen;

        if (!this.emojiPickerOpen) {
            this.$nextTick(() => {
                this.$refs.messageInput?.focus();
            });
        }
    },
    closeEmojiPicker() {
        this.emojiPickerOpen = false;
    },
    filteredCannedReplies() {
        const query = String(this.cannedQuery || '').trim().toLocaleLowerCase();

        if (query === '') {
            return this.cannedReplies;
        }

        return this.cannedReplies.filter((reply) => `${reply.title}\n${reply.body}`.toLocaleLowerCase().includes(query));
    },
    cannedReplyPreview(reply) {
        return String(reply?.body || '').split('\n')[0];
    },
    toggleCannedReplies() {
        if (this.cannedRepliesOpen) {
            this.closeCannedReplies(true);

            return;
        }

        this.closeMessageMenu();
        this.closeEmojiPicker();
        this.cannedQuery = '';
        this.cannedActiveIndex = 0;
        this.cannedRepliesOpen = true;
        this.$nextTick(() => this.$refs.cannedSearch?.focus());
    },
    closeCannedReplies(returnFocus = false) {
        if (!this.cannedRepliesOpen) {
            return;
        }

        this.cannedRepliesOpen = false;

        if (returnFocus) {
            this.$nextTick(() => this.$refs.cannedToggle?.focus());
        }
    },
    moveCannedSelection(step) {
        const count = this.filteredCannedReplies().length;

        this.cannedActiveIndex = count === 0 ? 0 : (this.cannedActiveIndex + step + count) % count;
        this.$nextTick(() => {
            this.$refs.cannedList?.querySelector(`[data-canned-index="${this.cannedActiveIndex}"]`)?.scrollIntoView({ block: 'nearest' });
        });
    },
    handleCannedKeydown(event) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            this.moveCannedSelection(event.key === 'ArrowDown' ? 1 : -1);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            const reply = this.filteredCannedReplies()[this.cannedActiveIndex];

            if (reply) {
                this.chooseCannedReply(reply);
            }
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            this.closeCannedReplies(true);
        }
    },
    chooseCannedReply(reply) {
        this.cannedRepliesOpen = false;
        this.insertAtCursor(String(reply?.body || ''));
    },
    insertEmoji(emoji) {
        this.closeEmojiPicker();
        this.insertAtCursor(String(emoji || ''));
    },
    insertAtCursor(text) {
        const symbol = String(text || '');

        if (symbol === '') {
            return;
        }

        const input = this.$refs.messageInput;
        const currentValue = String(this.draft || '');
        const start = input instanceof HTMLTextAreaElement
            ? Number(input.selectionStart ?? currentValue.length)
            : currentValue.length;
        const end = input instanceof HTMLTextAreaElement
            ? Number(input.selectionEnd ?? currentValue.length)
            : currentValue.length;

        this.draft = `${currentValue.slice(0, start)}${symbol}${currentValue.slice(end)}`;

        this.$nextTick(() => {
            const field = this.$refs.messageInput;

            if (field instanceof HTMLTextAreaElement) {
                const caretPosition = start + symbol.length;
                field.focus();
                field.setSelectionRange(caretPosition, caretPosition);
            }

            this.handleComposerInput();
        });
    },
    syncComposerInputHeight() {
        if (this.inputResizeFrame) {
            window.cancelAnimationFrame(this.inputResizeFrame);
        }

        this.inputResizeFrame = window.requestAnimationFrame(() => {
            this.inputResizeFrame = null;
            const input = this.$refs.messageInput;
            // The cap follows the viewport height as well as its width: a fixed pixel
            // ceiling eats a third of a short window when an edit opens a long message.
            const viewportHeight = window.visualViewport?.height || window.innerHeight || 0;
            const ceiling = window.innerWidth < 640 ? 96 : 120;
            const maxHeight = Math.max(72, Math.min(ceiling, Math.round(viewportHeight * 0.16) || ceiling));
            const minHeight = 24;

            if (!(input instanceof HTMLTextAreaElement)) {
                return;
            }

            input.style.height = `${minHeight}px`;
            input.style.overflowY = 'hidden';

            const nextHeight = Math.max(minHeight, Math.min(input.scrollHeight, maxHeight));

            input.style.height = `${nextHeight}px`;
            input.style.overflowY = input.scrollHeight > maxHeight ? 'auto' : 'hidden';

            if (input.scrollHeight > maxHeight) {
                input.scrollTop = input.scrollHeight;
            } else {
                input.scrollTop = 0;
            }
        });
    },
    openMessageMenu(event, message) {
        if (!this.messageHasActions(message)) {
            return;
        }

        this.closeEmojiPicker();

        const menuWidth = 192;
        const menuHeight = 220;
        const viewportPadding = 8;
        const isContextMenu = event?.type === 'contextmenu';
        const trigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
        const useTouchPopover = !isContextMenu && this.isTouchContextEnabled();

        if (!isContextMenu && this.messageMenu.open && Number(this.messageMenu.message?.id ?? 0) === Number(message.id)) {
            this.closeMessageMenu();
            return;
        }

        let x = Number(event?.clientX ?? 0);
        let y = Number(event?.clientY ?? 0);

        if (trigger && useTouchPopover) {
            const rect = trigger.getBoundingClientRect();
            x = rect.left + (rect.width / 2) - (menuWidth / 2);
            y = rect.top - menuHeight - 12;

            if (y < viewportPadding) {
                y = rect.bottom + 10;
            }
        } else if (!isContextMenu && trigger) {
            const rect = trigger.getBoundingClientRect();
            x = rect.right - menuWidth;
            y = rect.bottom + 8;
        }

        x = Math.max(viewportPadding, Math.min(x, window.innerWidth - menuWidth - viewportPadding));
        y = Math.max(viewportPadding, Math.min(y, window.innerHeight - menuHeight - viewportPadding));

        this.ignoreWindowClickUntil = Date.now() + (useTouchPopover ? 360 : 0);
        this.messageMenu = {
            open: true,
            mode: 'popover',
            x,
            y,
            message,
        };
    },
    handleWindowClick(event) {
        const target = event?.target instanceof Node ? event.target : null;

        if (target instanceof Node) {
            const emojiPicker = this.$refs.emojiPicker;
            const emojiToggle = this.$refs.emojiToggle;
            const cannedPanel = this.$refs.cannedPanel;
            const cannedToggle = this.$refs.cannedToggle;

            if ((emojiPicker instanceof HTMLElement && emojiPicker.contains(target))
                || (emojiToggle instanceof HTMLElement && emojiToggle.contains(target))
                || (cannedPanel instanceof HTMLElement && cannedPanel.contains(target))
                || (cannedToggle instanceof HTMLElement && cannedToggle.contains(target))) {
                return;
            }
        }

        if (Date.now() < Number(this.ignoreWindowClickUntil || 0)) {
            return;
        }

        this.closeMessageMenu();
        this.closeEmojiPicker();
        this.closeCannedReplies();
    },
    closeMessageMenu() {
        this.cancelMessageLongPress();

        if (!this.messageMenu.open) {
            return;
        }

        this.ignoreWindowClickUntil = 0;
        this.messageMenu = {
            open: false,
            mode: 'popover',
            x: 0,
            y: 0,
            message: null,
        };
    },
    queueMessageLongPress(event, message) {
        if (!this.isTouchContextEnabled() || !this.messageHasActions(message)) {
            return;
        }

        this.cancelMessageLongPress();
        const trigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;

        if (!trigger) {
            return;
        }

        this.pressMenuTimer = window.setTimeout(() => {
            this.pressMenuTimer = null;
            const rect = trigger.getBoundingClientRect();

            this.openMessageMenu({
                type: 'longpress',
                currentTarget: trigger,
                clientX: rect.left + (rect.width / 2),
                clientY: rect.top + Math.min(rect.height, 44),
            }, message);
        }, 420);
    },
    cancelMessageLongPress() {
        if (!this.pressMenuTimer) {
            return;
        }

        window.clearTimeout(this.pressMenuTimer);
        this.pressMenuTimer = null;
    },
    isTouchContextEnabled() {
        return Boolean(window.matchMedia?.('(pointer: coarse)').matches || window.innerWidth < 768);
    },
    setReply(message) {
        if (!message || message.isDeleted) {
            return;
        }

        this.closeEmojiPicker();
        this.contextMode = 'reply';
        this.contextMessage = message;
        this.error = '';
        this.$nextTick(() => {
            this.$refs.messageInput?.focus();
            this.syncComposerInputHeight();
        });
    },
    setEdit(message) {
        if (!message || !message.canEdit || message.isDeleted) {
            return;
        }

        this.closeEmojiPicker();
        this.contextMode = 'edit';
        this.contextMessage = message;
        this.draft = message.rawMessage || message.message || '';
        this.error = '';
        this.clearSelectedFiles();
        this.$nextTick(() => {
            this.$refs.messageInput?.focus();
            this.syncComposerInputHeight();
        });
    },
    async copyMessage(message) {
        const text = String(message?.rawMessage || message?.message || '').trim();

        if (!text) {
            return;
        }

        await this.copyText(text);
    },
    async copyTicketNumber() {
        const ticketNumber = String(this.ticket?.number || this.ticket?.publicId || '').trim();

        if (!ticketNumber) {
            return;
        }

        await this.copyText(ticketNumber, this.labels.ticketCopied);
    },
    openAttachment(attachment) {
        if (!attachment?.url) {
            return;
        }

        const previewUrl = this.attachmentPreviewUrl(attachment);

        this.activeAttachment = {
            ...attachment,
            resolvedUrl: previewUrl,
        };
        this.mediaModalOpen = true;
        this.attachmentLoading = false;
    },
    closeAttachment() {
        this.mediaModalOpen = false;
        this.activeAttachment = null;
        this.attachmentLoading = false;
    },
    attachmentCacheKey(attachment) {
        if (!attachment || typeof attachment !== 'object') {
            return '';
        }

        const uuid = String(attachment.uuid || '').trim();

        if (uuid !== '') {
            return uuid;
        }

        return String(attachment.url || '').trim();
    },
    cachedAttachmentUrl(attachment) {
        const key = this.attachmentCacheKey(attachment);

        return key ? (this.attachmentCache.get(key) || '') : '';
    },
    attachmentPreviewUrl(attachment) {
        if (!attachment) {
            return '';
        }

        const resolvedUrl = String(attachment.resolvedUrl || this.cachedAttachmentUrl(attachment) || '').trim();

        if (resolvedUrl !== '') {
            return resolvedUrl;
        }

        const previewUrl = String(attachment.previewUrl || '').trim();

        if (previewUrl !== '') {
            return previewUrl;
        }

        return String(attachment.url || '').trim();
    },
    attachmentDisplayUrl(attachment) {
        if (!attachment) {
            return '';
        }

        const resolvedUrl = this.attachmentPreviewUrl(attachment);

        if (resolvedUrl !== '') {
            return resolvedUrl;
        }

        return '';
    },
    activeAttachmentHref() {
        return this.attachmentDisplayUrl(this.activeAttachment) || '#';
    },
    warmAttachmentPreviews(messages = []) {
        const queue = Array.isArray(messages) ? messages : [messages];

        queue.forEach((message) => {
            const attachments = Array.isArray(message?.attachments) ? message.attachments : [];

            attachments.forEach((attachment) => {
                if (!this.shouldWarmAttachmentPreview(attachment)) {
                    return;
                }

                void this.resolveAttachmentUrl(attachment).catch(() => {});
            });
        });
    },
    shouldWarmAttachmentPreview(attachment) {
        if (!attachment?.url) {
            return false;
        }

        if (!this.isImageAttachment(attachment)) {
            return false;
        }

        if (this.cachedAttachmentUrl(attachment)) {
            return false;
        }

        return String(attachment?.previewUrl || '').trim() === ''
            && String(attachment?.resolvedUrl || '').trim() === '';
    },
    async resolveAttachmentUrl(attachment) {
        const key = this.attachmentCacheKey(attachment);

        if (!key || !attachment?.url) {
            return String(attachment?.url || '');
        }

        const cachedUrl = this.attachmentCache.get(key);

        if (cachedUrl) {
            return cachedUrl;
        }

        if (this.attachmentPendingRequests.has(key)) {
            return this.attachmentPendingRequests.get(key);
        }

        const request = fetch(String(attachment.url), {
            credentials: 'same-origin',
            headers: {
                Accept: String(attachment.mimeType || '*/*'),
                'X-Requested-With': 'XMLHttpRequest',
                'X-Locale': document.documentElement.lang || '',
            },
            cache: 'no-store',
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error('attachment_fetch_failed');
                }

                const blob = await response.blob();
                const objectUrl = URL.createObjectURL(blob);
                this.attachmentCache.set(key, objectUrl);
                this.hydrateAttachmentUrl(key, objectUrl);

                return objectUrl;
            })
            .finally(() => {
                this.attachmentPendingRequests.delete(key);
            });

        this.attachmentPendingRequests.set(key, request);

        return request;
    },
    hydrateAttachmentUrl(key, objectUrl) {
        if (!key || !objectUrl) {
            return;
        }

        this.messages = this.messages.map((message) => ({
            ...message,
            attachments: Array.isArray(message?.attachments)
                ? message.attachments.map((attachment) => (
                    this.attachmentCacheKey(attachment) === key
                        ? { ...attachment, resolvedUrl: objectUrl }
                        : attachment
                ))
                : [],
        }));

        if (this.activeAttachment && this.attachmentCacheKey(this.activeAttachment) === key) {
            this.activeAttachment = {
                ...this.activeAttachment,
                resolvedUrl: objectUrl,
            };
        }
    },
    purgeAttachmentCacheEntries(attachments) {
        if (!Array.isArray(attachments) || attachments.length === 0) {
            return;
        }

        attachments.forEach((attachment) => {
            const key = this.attachmentCacheKey(attachment);

            if (!key) {
                return;
            }

            const objectUrl = this.attachmentCache.get(key);

            if (objectUrl) {
                URL.revokeObjectURL(objectUrl);
                this.attachmentCache.delete(key);
            }

            this.attachmentPendingRequests.delete(key);

            if (this.activeAttachment && this.attachmentCacheKey(this.activeAttachment) === key) {
                this.closeAttachment();
            }
        });
    },
    clearAttachmentCache() {
        this.attachmentCache.forEach((objectUrl) => {
            if (typeof objectUrl === 'string' && objectUrl.startsWith('blob:')) {
                URL.revokeObjectURL(objectUrl);
            }
        });

        this.attachmentCache.clear();
        this.attachmentPendingRequests.clear();
    },
    isImageAttachment(attachment) {
        return String(attachment?.mimeType || '').startsWith('image/');
    },
    isPdfAttachment(attachment) {
        return String(attachment?.mimeType || '').toLowerCase() === 'application/pdf';
    },
    clearContext() {
        this.contextMode = '';
        this.contextMessage = null;
        this.error = '';
    },
    resetComposerState() {
        if (this.typingTimer) {
            window.clearTimeout(this.typingTimer);
            this.typingTimer = null;
        }

        if (this.typingActive && !document.hidden) {
            this.touchPresence(false, {
                active: this.isPresenceActive(),
                read: false,
            });
        }

        this.typingActive = false;
        this.draft = '';
        this.closeEmojiPicker();
        this.clearContext();
        this.clearSelectedFiles();
        this.closeMessageMenu();
        this.syncComposerInputHeight();
    },
    cancelContext() {
        const wasEditing = this.contextMode === 'edit';

        this.clearContext();

        if (wasEditing) {
            this.draft = '';
            this.syncComposerInputHeight();
        }
    },
    contextTitle() {
        if (this.contextMode === 'edit') {
            return this.labels.editingMessage;
        }

        return this.labels.replyingTo;
    },
    contextText() {
        return this.snippet(this.contextMessage?.rawMessage || this.contextMessage?.message || '', 160);
    },
    async onFilesChanged(event) {
        const input = event?.target;
        const files = Array.from(input?.files || []);

        this.error = '';

        if (files.length === 0) {
            return;
        }

        if (input) {
            input.value = '';
        }

        await this.ingestSelectedFiles(files, {
            append: true,
            input,
            resetInput: false,
        });
    },
    removeSelectedFile(fileId) {
        if (!fileId) {
            return;
        }

        const entry = this.selectedFiles.find((file) => file.id === fileId);

        if (entry?.previewUrl) {
            URL.revokeObjectURL(entry.previewUrl);
        }

        this.selectedFiles = this.selectedFiles.filter((file) => file.id !== fileId);
        this.error = '';
    },
    async prepareUploadFiles(files) {
        const prepared = [];

        for (const file of files) {
            const nextFile = await this.prepareUploadFile(file);
            prepared.push(nextFile);
        }

        return prepared;
    },
    async prepareUploadFile(file) {
        if (!file) {
            throw new Error(this.labels.uploadError);
        }

        const maxFileBytes = Number(this.upload.maxFileBytes || 0);
        let nextFile = file;

        if (this.isCompressibleImage(file) && this.shouldCompressImage(file)) {
            try {
                nextFile = await this.compressImageFile(file);
            } catch (_) {
                nextFile = file;
            }
        }

        if (maxFileBytes > 0 && Number(nextFile.size || 0) > maxFileBytes) {
            throw new Error(this.labels.fileTooLarge
                .replace(':name', nextFile.name || file.name || 'file')
                .replace(':size', this.fileSize(maxFileBytes)));
        }

        return nextFile;
    },
    isCompressibleImage(file) {
        const type = String(file?.type || '').toLowerCase();

        return ['image/jpeg', 'image/png', 'image/webp'].includes(type);
    },
    shouldCompressImage(file) {
        return Number(file?.size || 0) > 0;
    },
    async compressImageFile(file) {
        const source = await this.loadImageSource(file);
        const maxDimension = Math.max(256, Number(this.upload.imageMaxDimension || 2400));
        let width = Number(source.width || 0);
        let height = Number(source.height || 0);

        if (width < 1 || height < 1) {
            source.cleanup?.();
            throw new Error(this.labels.imageProcessingError);
        }

        const largestDimension = Math.max(width, height);

        if (largestDimension > maxDimension) {
            const scale = maxDimension / largestDimension;
            width = Math.max(1, Math.round(width * scale));
            height = Math.max(1, Math.round(height * scale));
        }

        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;

        const context = canvas.getContext('2d');

        if (!context) {
            source.cleanup?.();
            throw new Error(this.labels.imageProcessingError);
        }

        context.drawImage(source.image, 0, 0, width, height);
        source.cleanup?.();

        const targetBytes = Math.max(
            200 * 1024,
            Number(this.upload.preferredImageMaxBytes || this.upload.maxFileBytes || file.size || 0)
        );
        const dimensions = [
            { width, height },
            { width: Math.max(1, Math.round(width * 0.88)), height: Math.max(1, Math.round(height * 0.88)) },
            { width: Math.max(1, Math.round(width * 0.76)), height: Math.max(1, Math.round(height * 0.76)) },
        ];
        const qualities = [0.92, 0.84, 0.76, 0.68, 0.6];
        const preferredTypes = Array.from(new Set([
            String(file.type || '').toLowerCase(),
            'image/jpeg',
            'image/webp',
            'image/png',
        ].filter((type) => type !== '')));
        let bestBlob = null;

        for (const dimension of dimensions) {
            if (dimension.width !== canvas.width || dimension.height !== canvas.height) {
                canvas.width = dimension.width;
                canvas.height = dimension.height;
                const resizedContext = canvas.getContext('2d');

                if (!resizedContext) {
                    continue;
                }

                resizedContext.drawImage(source.image, 0, 0, dimension.width, dimension.height);
            }

            for (const type of preferredTypes) {
                for (const quality of qualities) {
                    const blob = await this.canvasToBlob(canvas, type, quality);

                    if (!blob) {
                        continue;
                    }

                    if (!bestBlob || blob.size < bestBlob.size) {
                        bestBlob = blob;
                    }

                    if (blob.size <= targetBytes && blob.size < Number(file.size || 0)) {
                        return new File([blob], this.replaceFileExtension(file.name, supportExtensionForMimeType(blob.type || type)), {
                            type: blob.type || type,
                            lastModified: Date.now(),
                        });
                    }
                }
            }
        }

        if (!bestBlob || bestBlob.size >= Number(file.size || 0)) {
            return file;
        }

        return new File([bestBlob], this.replaceFileExtension(file.name, supportExtensionForMimeType(bestBlob.type || file.type)), {
            type: bestBlob.type || file.type || 'application/octet-stream',
            lastModified: Date.now(),
        });
    },
    loadImageSource(file) {
        return new Promise((resolve, reject) => {
            const image = new Image();
            const objectUrl = URL.createObjectURL(file);

            image.onload = () => resolve({
                image,
                width: image.naturalWidth || image.width,
                height: image.naturalHeight || image.height,
                cleanup: () => URL.revokeObjectURL(objectUrl),
            });
            image.onerror = () => {
                URL.revokeObjectURL(objectUrl);
                reject(new Error(this.labels.imageProcessingError));
            };
            image.src = objectUrl;
        });
    },
    canvasToBlob(canvas, type, quality) {
        return new Promise((resolve) => {
            if (!(canvas instanceof HTMLCanvasElement) || typeof canvas.toBlob !== 'function') {
                resolve(null);
                return;
            }

            canvas.toBlob((blob) => resolve(blob), type, quality);
        });
    },
    replaceFileExtension(filename, extension) {
        const base = String(filename || 'attachment').replace(/\.[^.]+$/, '');

        return `${base || 'attachment'}.${extension}`;
    },
    clearSelectedFiles(resetInput = true) {
        this.selectedFiles.forEach((file) => {
            if (file.previewUrl) {
                URL.revokeObjectURL(file.previewUrl);
            }
        });
        this.selectedFiles = [];

        if (resetInput && this.$refs.fileInput) {
            this.$refs.fileInput.value = '';
        }
    },
    buildSelectedFileEntry(file) {
        return {
            id: `${supportFileIdentity(file)}-${Math.random().toString(36).slice(2, 8)}`,
            file,
            name: file.name,
            size: file.size,
            type: file.type,
            previewUrl: file.type?.startsWith('image/') ? URL.createObjectURL(file) : '',
        };
    },
    releaseSelectedFileEntries(entries) {
        if (!Array.isArray(entries)) {
            return;
        }

        entries.forEach((entry) => {
            if (entry?.previewUrl) {
                URL.revokeObjectURL(entry.previewUrl);
            }
        });
    },
    mergeSelectedFiles(existingEntries, nextEntries) {
        const seen = new Set();
        const merged = [];

        [...existingEntries, ...nextEntries].forEach((entry) => {
            const key = supportFileIdentity(entry?.file);

            if (!key || seen.has(key)) {
                if (nextEntries.includes(entry) && entry?.previewUrl) {
                    URL.revokeObjectURL(entry.previewUrl);
                }

                return;
            }

            seen.add(key);
            merged.push(entry);
        });

        return merged;
    },
    async ingestSelectedFiles(files, { append = false, input = null, resetInput = false } = {}) {
        const incomingFiles = Array.isArray(files)
            ? files.filter((file) => file instanceof File)
            : [];

        if (incomingFiles.length === 0) {
            if (resetInput && input) {
                input.value = '';
            }

            return;
        }

        if (this.contextMode === 'edit') {
            this.error = this.labels.editTextOnly;

            if (resetInput && input) {
                input.value = '';
            }

            return;
        }

        const existingEntries = append ? [...this.selectedFiles] : [];

        if (this.upload.maxFiles > 0 && existingEntries.length + incomingFiles.length > this.upload.maxFiles) {
            this.error = this.labels.fileCountExceeded.replace(':count', String(this.upload.maxFiles));

            if (resetInput && input) {
                input.value = '';
            }

            return;
        }

        this.filesProcessing = true;

        try {
            const preparedFiles = await this.prepareUploadFiles(incomingFiles);
            const nextEntries = preparedFiles.map((file) => this.buildSelectedFileEntry(file));
            const mergedEntries = append ? this.mergeSelectedFiles(existingEntries, nextEntries) : nextEntries;
            const totalBytes = mergedEntries.reduce((sum, entry) => sum + Number(entry?.size || 0), 0);

            if (this.upload.maxFiles > 0 && mergedEntries.length > this.upload.maxFiles) {
                this.releaseSelectedFileEntries(nextEntries);
                throw new Error(this.labels.fileCountExceeded.replace(':count', String(this.upload.maxFiles)));
            }

            if (this.upload.maxTotalBytes > 0 && totalBytes > this.upload.maxTotalBytes) {
                this.releaseSelectedFileEntries(nextEntries);
                throw new Error(this.labels.filesTooLargeTotal.replace(':size', this.fileSize(this.upload.maxTotalBytes)));
            }

            if (!append) {
                this.releaseSelectedFileEntries(this.selectedFiles);
            }

            this.selectedFiles = mergedEntries;

        } catch (error) {
            this.error = error?.message || this.labels.uploadError;

            if (!append) {
                this.clearSelectedFiles(false);
            }
        } finally {
            this.filesProcessing = false;

            if (resetInput && input) {
                input.value = '';
            }
        }
    },
    statusClass(status = this.ticket.status) {
        if (['answered', 'resolved'].includes(status)) {
            return 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20';
        }

        if (status === 'waiting_user') {
            return 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20';
        }

        if (['closed', 'rejected'].includes(status)) {
            return 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700';
        }

        return 'bg-brand-50 text-brand-700 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20';
    },
    fileSize(bytes) {
        const size = Number(bytes || 0);

        if (size < 1024) {
            return `${size} B`;
        }

        if (size < 1048576) {
            return `${Math.round((size / 1024) * 10) / 10} KB`;
        }

        return `${Math.round((size / 1048576) * 10) / 10} MB`;
    },
    canSubmit() {
        return this.canReply && !this.submitting && !this.filesProcessing && !this.draftTooLong() && (
            this.draft.trim() !== '' || (this.contextMode !== 'edit' && this.selectedFiles.length > 0)
        );
    },
    async submitReply() {
        if (!this.canSubmit()) {
            return;
        }

        this.error = '';
        this.submitting = true;
        let pendingMessageId = 0;

        try {
            if (this.contextMode === 'edit') {
                await this.submitEdit();
                return;
            }

            const messageText = this.draft.trim();
            const replyTo = this.contextMode === 'reply' && this.contextMessage?.id
                ? {
                    id: Number(this.contextMessage.id),
                    senderRef: String(this.contextMessage.senderRef || ''),
                    senderName: this.contextMessage.senderName || '',
                    message: this.contextMessage.isDeleted
                        ? (this.contextMessage.message || this.labels.messageDeleted)
                        : this.snippet(this.contextMessage.rawMessage || this.contextMessage.message || '', 140),
                    isDeleted: Boolean(this.contextMessage.isDeleted),
                }
                : null;
            const selectedFiles = this.selectedFiles.map((entry) => ({ ...entry }));
            const formData = new FormData();
            formData.append('message', messageText);

            if (replyTo?.id) {
                formData.append('reply_to_id', String(replyTo.id));
            }

            selectedFiles.forEach((entry) => {
                if (entry?.file instanceof File) {
                    formData.append('attachments[]', entry.file);
                }
            });

            pendingMessageId = this.insertPendingMessage(
                this.buildOptimisticMessage(messageText, selectedFiles, replyTo)
            );

            this.setPendingMessageProgress(pendingMessageId, selectedFiles.length > 0 ? 5 : 100);
            const requestPromise = selectedFiles.length > 0
                ? this.requestWithUploadProgress(this.urls.reply, formData, (event) => {
                    if (!event?.lengthComputable || Number(event.total ?? 0) <= 0) {
                        this.setPendingMessageProgress(pendingMessageId, 45);
                        return;
                    }

                    const progress = Math.round((Number(event.loaded ?? 0) / Number(event.total ?? 1)) * 92);
                    this.setPendingMessageProgress(pendingMessageId, Math.max(5, Math.min(92, progress)));
                })
                : this.request(this.urls.reply, {
                    method: 'POST',
                    headers: this.headers(),
                    body: formData,
                });

            this.draft = '';
            this.clearContext();
            this.clearSelectedFiles();
            this.closeEmojiPicker();
            this.typingActive = false;
            this.syncComposerInputHeight();

            const payload = await requestPromise;

            if (payload?.data?.message) {
                this.setPendingMessageProgress(pendingMessageId, 100);

                if (!this.replacePendingMessage(pendingMessageId, payload.data.message)) {
                    this.addMessage(payload.data.message);
                }
            }

            if (payload?.data?.ticket) {
                this.applyTicketUpdated({ ticket: payload.data.ticket });
            }
        } catch (error) {
            this.error = error.message || this.labels.uploadError;
            if (pendingMessageId !== 0) {
                this.markPendingMessageFailed(pendingMessageId);
            }
        } finally {
            this.submitting = false;
        }
    },
    async submitEdit() {
        const message = this.contextMessage;

        if (!message?.id) {
            return;
        }

        const payload = await this.request(this.messageUrl(this.urls.updateMessage, message), {
            method: 'PATCH',
            headers: this.headers(true),
            body: JSON.stringify({
                message: this.draft.trim(),
            }),
        });

        if (payload?.data?.message) {
            this.updateMessageInList(payload.data.message);
        }

        if (payload?.data?.ticket) {
            this.applyTicketUpdated({ ticket: payload.data.ticket });
        }

        this.draft = '';
        this.clearContext();
    },
    async deleteMessage(message) {
        if (!message?.id || !message.canDelete || message.isDeleted) {
            return;
        }

        try {
            const payload = await this.request(this.messageUrl(this.urls.deleteMessage, message), {
                method: 'DELETE',
                headers: this.headers(),
            });

            if (payload?.data?.message) {
                this.updateMessageInList(payload.data.message);
            }

            if (payload?.data?.ticket) {
                this.applyTicketUpdated({ ticket: payload.data.ticket });
            }
        } catch (error) {
            this.error = error.message || this.labels.uploadError;
        }
    },
    async closeTicket() {
        if (!this.canClose || this.closing) {
            return;
        }

        this.closing = true;
        this.error = '';

        try {
            const payload = await this.request(this.urls.close, {
                method: 'POST',
                headers: this.headers(),
            });

            if (payload?.data?.ticket) {
                this.applyTicketUpdated({ ticket: payload.data.ticket });
            }

            this.canClose = false;
            this.closeConfirmOpen = false;
        } catch (error) {
            this.error = error.message || this.labels.uploadError;
        } finally {
            this.closing = false;
        }
    },
    async sendAiFeedback(feedback) {
        if (!this.isTicketOwner || this.aiFeedbackSending || !this.urls.aiFeedback) {
            return;
        }

        this.aiFeedbackSending = true;
        this.error = '';

        try {
            const payload = await this.request(this.urls.aiFeedback, {
                method: 'POST',
                headers: this.headers(true),
                body: JSON.stringify({ feedback }),
            });

            if (payload?.data?.ticket) {
                this.applyTicketUpdated({ ticket: payload.data.ticket });
            }
        } catch (error) {
            this.error = error.message || this.labels.uploadError;
        } finally {
            this.aiFeedbackSending = false;
        }
    },
    async reopenTicket() {
        if (!this.canReopen || this.reopening) {
            return;
        }

        this.reopening = true;
        this.error = '';

        try {
            const payload = await this.request(this.urls.reopen, {
                method: 'POST',
                headers: this.headers(),
            });

            if (payload?.data?.ticket) {
                this.applyTicketUpdated({ ticket: payload.data.ticket });
            }

            this.canClose = true;
        } catch (error) {
            this.error = error.message || this.labels.uploadError;
        } finally {
            this.reopening = false;
        }
    },
    async request(url, options = {}) {
        if (!url) {
            throw new Error(this.labels.uploadError);
        }

        const { response, payload } = await requestJsonWithSessionRecovery(url, options);

        if (!response.ok) {
            // The field error first: a 422 wrapper carries a generic sentence that hides
            // which rule refused the reply, so the sender never learns what to change.
            const message = response.status >= 500
                ? this.labels.uploadError
                : firstPayloadError(payload) || payload.message || this.labels.uploadError;

            throw new Error(message);
        }

        return payload;
    },
    handleInputKeydown(event) {
        if (event.key === 'Escape' && this.emojiPickerOpen) {
            event.preventDefault();
            this.closeEmojiPicker();
            return;
        }

        if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.altKey && !event.metaKey) {
            event.preventDefault();
            this.submitReply();
        }

        if (event.key === 'Escape' && this.contextMode) {
            event.preventDefault();
            this.cancelContext();
        }
    },
    async loadOlderMessages() {
        if (this.loadingOlderMessages || !this.hasOlderMessages || !this.urls.olderMessages) {
            return;
        }

        const oldest = this.messages[0];
        if (!oldest || !oldest.id) {
            this.hasOlderMessages = false;
            return;
        }

        this.loadingOlderMessages = true;

        try {
            const response = await fetch(`${this.urls.olderMessages}?before=${encodeURIComponent(oldest.id)}`, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
            });

            if (!response.ok) {
                return;
            }

            const payload = await response.json();
            const older = Array.isArray(payload?.data?.messages) ? payload.data.messages : [];
            const known = new Set(this.messages.map((message) => message.id));

            this.messages = older.filter((message) => !known.has(message.id)).concat(this.messages);
            this.hasOlderMessages = Boolean(payload?.data?.hasOlderMessages);
        } catch (_) {
            // Keeping the button available is the recovery path.
        } finally {
            this.loadingOlderMessages = false;
        }
    },

    handleThreadScroll() {
        if (this.threadScrollFrame) {
            return;
        }

        this.threadScrollFrame = window.requestAnimationFrame(() => {
            this.threadScrollFrame = null;
            this.atBottom = this.isNearBottom();

            if (!this.atBottom) {
                return;
            }

            const shouldMarkRead = Boolean(this.unreadDividerMessageId);
            this.clearUnreadDivider();

            if (shouldMarkRead && this.shouldMarkMessagesRead()) {
                this.touchPresence(null, {
                    active: true,
                    read: true,
                });
            }
        });
    },
    scrollToMessage(messageId) {
        const target = this.$refs.messageList?.querySelector(`[data-message-id="${messageId}"]`);

        if (!target) {
            return;
        }

        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        target.classList.add('ring-2', 'ring-brand-300', 'ring-offset-2', 'ring-offset-white', 'dark:ring-offset-gray-900');
        window.setTimeout(() => {
            target.classList.remove('ring-2', 'ring-brand-300', 'ring-offset-2', 'ring-offset-white', 'dark:ring-offset-gray-900');
        }, 1800);
    },
    snippet(value, limit = 120) {
        const text = String(value || '').replace(/\s+/g, ' ').trim();

        if (text.length <= limit) {
            return text;
        }

        return `${text.slice(0, Math.max(0, limit - 1))}...`;
    },
    seedUnreadDivider() {
        // The controller reads the pointer before it advances it, so a reload lands on
        // the first message the last visit did not see rather than at the bottom.
        const firstUnread = this.messages.find((item) => item
            && ! item.isOwn
            && Number(item.id ?? 0) > this.lastReadMessageId);

        if (! firstUnread) {
            this.atBottom = true;
            this.scrollToBottom();
            return;
        }

        this.unreadDividerMessageId = Number(firstUnread.id ?? 0);
        this.unreadDividerPinned = true;
        this.unreadFrom = this.unreadDividerMessageId;
        this.syncDocumentTitle();
        this.$nextTick(() => {
            this.scrollToMessage(firstUnread.id);
            this.atBottom = this.isNearBottom();
        });
    },
    jumpToLatest() {
        this.scrollToBottom();
        this.atBottom = true;
        this.dismissUnreadDivider();

        if (this.shouldMarkMessagesRead()) {
            this.touchPresence(null, { active: true, read: true });
        }
    },
    unreadCount() {
        if (! this.unreadFrom) {
            return 0;
        }

        const from = this.messages.findIndex((item) => Number(item?.id ?? 0) === Number(this.unreadFrom));

        if (from < 0) {
            return 0;
        }

        return this.messages.slice(from).filter((item) => item && ! item.isOwn && ! item.isPending && ! item.isFailed).length;
    },
    syncDocumentTitle() {
        if (! this.baseDocumentTitle) {
            return;
        }

        const count = this.unreadCount();

        document.title = count > 0 ? `(${count}) ${this.baseDocumentTitle}` : this.baseDocumentTitle;
    },
    draftLength() {
        // Code points, because the server counts with mb_strlen: String.length would
        // charge two for every emoji and refuse a draft the endpoint would accept.
        return Array.from(this.draft ?? '').length;
    },
    draftTooLong() {
        return this.draftLength() > this.messageMaxLength;
    },
    showDraftCounter() {
        return this.draftLength() > Math.floor(this.messageMaxLength * 0.8);
    },
    messageHtml(message) {
        return message?.isDeleted ? linkifySupportText(message?.message ?? '') : renderSupportMarkdown(message?.message ?? '');
    },
    isNearBottom() {
        const list = this.$refs.messageList;

        if (!list) {
            return true;
        }

        return (list.scrollHeight - list.scrollTop - list.clientHeight) < 120;
    },
    scrollToBottom() {
        this.$nextTick(() => {
            const list = this.$refs.messageList;

            if (list) {
                list.scrollTop = list.scrollHeight;
            }
        });
    },
});

window.supportAttachmentUpload = (config = {}) => ({
    upload: {
        maxFiles: Number(config.upload?.maxFiles ?? 5),
        maxFileBytes: Number(config.upload?.maxFileBytes ?? 0),
        maxTotalBytes: Number(config.upload?.maxTotalBytes ?? 0),
        preferredImageMaxBytes: Number(config.upload?.preferredImageMaxBytes ?? 0),
        imageMaxDimension: Number(config.upload?.imageMaxDimension ?? 2400),
    },
    labels: {
        fileTooLarge: config.labels?.fileTooLarge ?? 'The file ":name" exceeds the allowed size of :size.',
        filesTooLargeTotal: config.labels?.filesTooLargeTotal ?? 'Selected files exceed the total upload limit of :size.',
        fileCountExceeded: config.labels?.fileCountExceeded ?? 'You can attach up to :count files.',
        imageProcessingError: config.labels?.imageProcessingError ?? 'The image could not be prepared for upload.',
        uploadError: config.labels?.uploadError ?? 'Could not prepare the files.',
        selectedFiles: config.labels?.selectedFiles ?? ':count selected',
        removeAttachment: config.labels?.removeAttachment ?? 'Remove attachment',
    },
    selectedFiles: [],
    processing: false,
    dragOver: false,
    error: '',
    async onFilesChanged(event) {
        const input = event?.target;
        const files = Array.from(input?.files || []);

        this.error = '';

        if (files.length === 0) {
            return;
        }

        if (input) {
            input.value = '';
        }

        await this.ingestSelectedFiles(files, {
            append: true,
            input,
            resetInput: false,
        });
    },
    async prepareUploadFiles(files) {
        const prepared = [];

        for (const file of files) {
            prepared.push(await this.prepareUploadFile(file));
        }

        return prepared;
    },
    async prepareUploadFile(file) {
        if (!file) {
            throw new Error(this.labels.uploadError);
        }

        const maxFileBytes = Number(this.upload.maxFileBytes || 0);
        let nextFile = file;

        if (this.isCompressibleImage(file) && this.shouldCompressImage(file)) {
            try {
                nextFile = await this.compressImageFile(file);
            } catch (_) {
                nextFile = file;
            }
        }

        if (maxFileBytes > 0 && Number(nextFile.size || 0) > maxFileBytes) {
            throw new Error(this.labels.fileTooLarge
                .replace(':name', nextFile.name || file.name || 'file')
                .replace(':size', this.fileSize(maxFileBytes)));
        }

        return nextFile;
    },
    isCompressibleImage(file) {
        const type = String(file?.type || '').toLowerCase();

        return ['image/jpeg', 'image/png', 'image/webp'].includes(type);
    },
    shouldCompressImage(file) {
        return Number(file?.size || 0) > 0;
    },
    async compressImageFile(file) {
        const source = await this.loadImageSource(file);
        const maxDimension = Math.max(256, Number(this.upload.imageMaxDimension || 2400));
        let width = Number(source.width || 0);
        let height = Number(source.height || 0);

        if (width < 1 || height < 1) {
            source.cleanup?.();
            throw new Error(this.labels.imageProcessingError);
        }

        const largestDimension = Math.max(width, height);

        if (largestDimension > maxDimension) {
            const scale = maxDimension / largestDimension;
            width = Math.max(1, Math.round(width * scale));
            height = Math.max(1, Math.round(height * scale));
        }

        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const context = canvas.getContext('2d');

        if (!context) {
            source.cleanup?.();
            throw new Error(this.labels.imageProcessingError);
        }

        const targetBytes = Math.max(
            200 * 1024,
            Number(this.upload.preferredImageMaxBytes || this.upload.maxFileBytes || file.size || 0)
        );
        const dimensions = [
            { width, height },
            { width: Math.max(1, Math.round(width * 0.88)), height: Math.max(1, Math.round(height * 0.88)) },
            { width: Math.max(1, Math.round(width * 0.76)), height: Math.max(1, Math.round(height * 0.76)) },
        ];
        const qualities = [0.92, 0.84, 0.76, 0.68, 0.6];
        const preferredTypes = Array.from(new Set([
            String(file.type || '').toLowerCase(),
            'image/jpeg',
            'image/webp',
            'image/png',
        ].filter((type) => type !== '')));
        let bestBlob = null;

        for (const dimension of dimensions) {
            canvas.width = dimension.width;
            canvas.height = dimension.height;
            const resizedContext = canvas.getContext('2d');

            if (!resizedContext) {
                continue;
            }

            resizedContext.drawImage(source.image, 0, 0, dimension.width, dimension.height);

            for (const type of preferredTypes) {
                for (const quality of qualities) {
                    const blob = await this.canvasToBlob(canvas, type, quality);

                    if (!blob) {
                        continue;
                    }

                    if (!bestBlob || blob.size < bestBlob.size) {
                        bestBlob = blob;
                    }

                    if (blob.size <= targetBytes && blob.size < Number(file.size || 0)) {
                        source.cleanup?.();

                        return new File([blob], this.replaceFileExtension(file.name, supportExtensionForMimeType(blob.type || type)), {
                            type: blob.type || type,
                            lastModified: Date.now(),
                        });
                    }
                }
            }
        }

        source.cleanup?.();

        if (!bestBlob || bestBlob.size >= Number(file.size || 0)) {
            return file;
        }

        return new File([bestBlob], this.replaceFileExtension(file.name, supportExtensionForMimeType(bestBlob.type || file.type)), {
            type: bestBlob.type || file.type || 'application/octet-stream',
            lastModified: Date.now(),
        });
    },
    async handlePaste(event) {
        const files = supportFilesFromTransfer(event?.clipboardData);

        if (files.length === 0) {
            return;
        }

        event.preventDefault();
        await this.ingestSelectedFiles(files, { append: true });
    },
    handleDragOver(event) {
        const files = supportFilesFromTransfer(event?.dataTransfer);

        if (files.length === 0) {
            return;
        }

        event.preventDefault();
        this.dragOver = true;
    },
    handleDragLeave(event) {
        if (!(event?.currentTarget instanceof HTMLElement)) {
            this.dragOver = false;
            return;
        }

        const relatedTarget = event.relatedTarget instanceof Node ? event.relatedTarget : null;

        if (relatedTarget && event.currentTarget.contains(relatedTarget)) {
            return;
        }

        this.dragOver = false;
    },
    async handleDrop(event) {
        const files = supportFilesFromTransfer(event?.dataTransfer);
        this.dragOver = false;

        if (files.length === 0) {
            return;
        }

        event.preventDefault();
        await this.ingestSelectedFiles(files, { append: true });
    },
    removeSelectedFile(fileId) {
        if (!fileId) {
            return;
        }

        const entry = this.selectedFiles.find((file) => file.id === fileId);

        if (entry?.previewUrl) {
            URL.revokeObjectURL(entry.previewUrl);
        }

        this.selectedFiles = this.selectedFiles.filter((file) => file.id !== fileId);
        this.applyPreparedFilesToInput();
        this.error = '';
    },
    loadImageSource(file) {
        return new Promise((resolve, reject) => {
            const image = new Image();
            const objectUrl = URL.createObjectURL(file);

            image.onload = () => resolve({
                image,
                width: image.naturalWidth || image.width,
                height: image.naturalHeight || image.height,
                cleanup: () => URL.revokeObjectURL(objectUrl),
            });
            image.onerror = () => {
                URL.revokeObjectURL(objectUrl);
                reject(new Error(this.labels.imageProcessingError));
            };
            image.src = objectUrl;
        });
    },
    canvasToBlob(canvas, type, quality) {
        return new Promise((resolve) => {
            if (!(canvas instanceof HTMLCanvasElement) || typeof canvas.toBlob !== 'function') {
                resolve(null);
                return;
            }

            canvas.toBlob((blob) => resolve(blob), type, quality);
        });
    },
    replaceFileExtension(filename, extension) {
        const base = String(filename || 'attachment').replace(/\.[^.]+$/, '');

        return `${base || 'attachment'}.${extension}`;
    },
    buildSelectedFileEntry(file) {
        return {
            id: `${supportFileIdentity(file)}-${Math.random().toString(36).slice(2, 8)}`,
            file,
            name: file.name,
            size: file.size,
            type: file.type,
            previewUrl: file.type?.startsWith('image/') ? URL.createObjectURL(file) : '',
        };
    },
    releaseSelectedFileEntries(entries) {
        if (!Array.isArray(entries)) {
            return;
        }

        entries.forEach((entry) => {
            if (entry?.previewUrl) {
                URL.revokeObjectURL(entry.previewUrl);
            }
        });
    },
    mergeSelectedFiles(existingEntries, nextEntries) {
        const seen = new Set();
        const merged = [];

        [...existingEntries, ...nextEntries].forEach((entry) => {
            const key = supportFileIdentity(entry?.file);

            if (!key || seen.has(key)) {
                if (nextEntries.includes(entry) && entry?.previewUrl) {
                    URL.revokeObjectURL(entry.previewUrl);
                }

                return;
            }

            seen.add(key);
            merged.push(entry);
        });

        return merged;
    },
    async ingestSelectedFiles(files, { append = false, input = null, resetInput = false } = {}) {
        const incomingFiles = Array.isArray(files)
            ? files.filter((file) => file instanceof File)
            : [];

        if (incomingFiles.length === 0) {
            if (resetInput && input) {
                input.value = '';
            }

            return;
        }

        const existingEntries = append ? [...this.selectedFiles] : [];

        if (this.upload.maxFiles > 0 && existingEntries.length + incomingFiles.length > this.upload.maxFiles) {
            this.error = this.labels.fileCountExceeded.replace(':count', String(this.upload.maxFiles));

            if (resetInput && input) {
                input.value = '';
            }

            return;
        }

        this.processing = true;

        try {
            const preparedFiles = await this.prepareUploadFiles(incomingFiles);
            const nextEntries = preparedFiles.map((file) => this.buildSelectedFileEntry(file));
            const mergedEntries = append ? this.mergeSelectedFiles(existingEntries, nextEntries) : nextEntries;
            const totalBytes = mergedEntries.reduce((sum, entry) => sum + Number(entry?.size || 0), 0);

            if (this.upload.maxFiles > 0 && mergedEntries.length > this.upload.maxFiles) {
                this.releaseSelectedFileEntries(nextEntries);
                throw new Error(this.labels.fileCountExceeded.replace(':count', String(this.upload.maxFiles)));
            }

            if (this.upload.maxTotalBytes > 0 && totalBytes > this.upload.maxTotalBytes) {
                this.releaseSelectedFileEntries(nextEntries);
                throw new Error(this.labels.filesTooLargeTotal.replace(':size', this.fileSize(this.upload.maxTotalBytes)));
            }

            if (!append) {
                this.releaseSelectedFileEntries(this.selectedFiles);
            }

            this.selectedFiles = mergedEntries;
            this.applyPreparedFilesToInput();
        } catch (error) {
            this.error = error?.message || this.labels.uploadError;

            if (!append) {
                this.clearSelectedFiles(false);
            }
        } finally {
            this.processing = false;

            if (resetInput && input) {
                input.value = '';
            }
        }
    },
    applyPreparedFilesToInput() {
        const input = this.$refs.fileInput;

        if (!input || typeof DataTransfer === 'undefined') {
            return;
        }

        const transfer = new DataTransfer();
        this.selectedFiles.forEach((entry) => {
            if (entry?.file instanceof File) {
                transfer.items.add(entry.file);
            }
        });
        input.files = transfer.files;
    },
    clearSelectedFiles(resetInput = true) {
        this.selectedFiles.forEach((file) => {
            if (file.previewUrl) {
                URL.revokeObjectURL(file.previewUrl);
            }
        });

        this.selectedFiles = [];

        if (resetInput && this.$refs.fileInput) {
            this.$refs.fileInput.value = '';
        }
    },
    selectedFilesLabel() {
        return this.labels.selectedFiles.replace(':count', String(this.selectedFiles.length));
    },
    fileSize(bytes) {
        const size = Number(bytes || 0);

        if (size < 1024) {
            return `${size} B`;
        }

        if (size < 1048576) {
            return `${Math.round((size / 1024) * 10) / 10} KB`;
        }

        return `${Math.round((size / 1048576) * 10) / 10} MB`;
    },
});

window.dashboardAnnouncement = (config = {}) => ({
    visible: true,
    dismissing: false,
    dismissUrl: typeof config.dismissUrl === 'string' ? config.dismissUrl : '',
    dismissFailedMessage: typeof config.dismissFailedMessage === 'string' ? config.dismissFailedMessage : '',
    async dismiss() {
        if (this.dismissing || this.dismissUrl === '') {
            return;
        }

        this.dismissing = true;
        this.visible = false;

        try {
            const { response, payload, csrfMismatch } = await requestJsonWithSessionRecovery(this.dismissUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
            });

            if (csrfMismatch) {
                return;
            }

            if (!response.ok) {
                throw new Error(payload?.message || this.dismissFailedMessage);
            }
        } catch (error) {
            this.visible = true;
            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'danger',
                    message: error?.message || this.dismissFailedMessage,
                },
            }));
        } finally {
            this.dismissing = false;
        }
    },
});

window.dashboardCountryPrompt = (config = {}) => ({
    open: Boolean(config.open),
    required: Boolean(config.required),
    currentUserId: Number(config.currentUserId ?? 0),
    saveUrl: typeof config.saveUrl === 'string' ? config.saveUrl : '',
    popularCountryCodes: Array.isArray(config.popularCountryCodes)
        ? config.popularCountryCodes.map((code) => String(code || '').trim().toUpperCase()).filter((code) => code !== '')
        : ['UZ', 'RU', 'US', 'KZ', 'TR'],
    selectedCountryId: config.selectedCountryId ? String(config.selectedCountryId) : '',
    suggestedCountryId: config.suggestedCountryId ? String(config.suggestedCountryId) : '',
    countries: Array.isArray(config.countries)
        ? config.countries.map((country) => ({
            id: Number(country?.id ?? 0),
            name: String(country?.name || '').trim(),
            code: String(country?.code || '').trim().toUpperCase(),
            flag: String(country?.flag || ''),
            flagUrl: typeof country?.flagUrl === 'string' ? country.flagUrl.trim() : '',
        }))
            .filter((country) => country.id > 0 && country.name !== '' && country.code !== '')
            .sort((left, right) => left.name.localeCompare(right.name, undefined, { sensitivity: 'base' }))
        : [],
    labels: {
        title: config.labels?.title ?? 'Select your country',
        subtitle: config.labels?.subtitle ?? '',
        helpTitle: config.labels?.helpTitle ?? 'Why this matters',
        helper: config.labels?.helper ?? '',
        searchPlaceholder: config.labels?.searchPlaceholder ?? 'Country name or code',
        selectedLabel: config.labels?.selectedLabel ?? 'Selected',
        suggested: config.labels?.suggested ?? 'Suggested from your approximate network location',
        emptyTitle: config.labels?.emptyTitle ?? 'No results found',
        emptyHint: config.labels?.emptyHint ?? 'Try searching by ISO code or English name.',
        popularTitle: config.labels?.popularTitle ?? 'Popular countries',
        allTitle: config.labels?.allTitle ?? 'All countries',
        save: config.labels?.save ?? 'Save',
        saving: config.labels?.saving ?? 'Saving...',
        saveFailed: config.labels?.saveFailed ?? 'Could not save the country.',
        saved: config.labels?.saved ?? 'Country saved.',
        unavailable: config.labels?.unavailable ?? 'Country catalog is unavailable right now.',
        close: config.labels?.close ?? 'Close',
    },
    profile: config.profile && typeof config.profile === 'object' ? config.profile : null,
    search: '',
    saving: false,
    error: '',
    helpOpen: false,
    activeCountryId: config.selectedCountryId ? Number(config.selectedCountryId) : 0,
    activeOptionScrollFrame: 0,
    init() {

        if (!this.required && this.isDismissed()) {
            this.open = false;
        }

        this.syncBodyLock();
        this.$watch('open', (value) => {
            this.syncBodyLock();

            if (value) {
                this.syncActiveCountry();
            } else {
                this.helpOpen = false;
            }
        });
        this.$watch('search', () => this.syncActiveCountry());

        if (this.open) {
            this.syncActiveCountry();
            this.focusSearch();
        }
    },
    destroy() {
        if (this.activeOptionScrollFrame) {
            window.cancelAnimationFrame(this.activeOptionScrollFrame);
            this.activeOptionScrollFrame = 0;
        }

        this.releaseBodyLock();
    },
    releaseBodyLock() {
        document.body.style.removeProperty('overflow');
    },
    syncBodyLock() {
        if (this.open) {
            document.body.style.overflow = 'hidden';
            this.focusSearch();
            return;
        }

        this.releaseBodyLock();
    },
    dismissStorage() {
        return window.sessionStorage ?? window.localStorage ?? null;
    },
    dismissStorageKey() {
        return `edugames:dashboard-country-prompt:${this.currentUserId || 'guest'}`;
    },
    isDismissed() {
        if (this.required) {
            return false;
        }

        try {
            return this.dismissStorage()?.getItem(this.dismissStorageKey()) === '1';
        } catch (_) {
            return false;
        }
    },
    rememberDismissed() {
        if (this.required) {
            return;
        }

        try {
            this.dismissStorage()?.setItem(this.dismissStorageKey(), '1');
        } catch (_) {
            // Ignore storage failures and continue with a volatile dismiss.
        }
    },
    clearDismissed() {
        try {
            this.dismissStorage()?.removeItem(this.dismissStorageKey());
        } catch (_) {
            // Ignore storage failures.
        }
    },
    dismiss() {
        if (this.required) {
            return;
        }

        this.rememberDismissed();
        this.error = '';
        this.helpOpen = false;
        this.open = false;
    },
    focusSearch() {
        this.$nextTick(() => this.$refs.countrySearch?.focus());
    },
    toggleHelp() {
        this.helpOpen = !this.helpOpen;
    },
    normalizeCountryQuery(value) {
        return String(value || '').trim().toLowerCase();
    },
    hasQuery() {
        return this.normalizeCountryQuery(this.search) !== '';
    },
    countryMatchesQuery(country, query) {
        const name = String(country?.name || '').trim().toLowerCase();
        const code = String(country?.code || '').trim().toLowerCase();

        return name.includes(query) || code.includes(query);
    },
    alphabeticCountries() {
        return this.countries;
    },
    filteredCountries() {
        const query = this.normalizeCountryQuery(this.search);

        if (query === '') {
            return this.alphabeticCountries();
        }

        return this.alphabeticCountries().filter((country) => this.countryMatchesQuery(country, query));
    },
    popularCountries() {
        if (this.hasQuery()) {
            return [];
        }

        const countriesByCode = new Map(this.alphabeticCountries().map((country) => [country.code, country]));

        return this.popularCountryCodes
            .map((code) => countriesByCode.get(code) || null)
            .filter((country) => country !== null);
    },
    remainingCountries() {
        const countries = this.filteredCountries();

        if (this.hasQuery()) {
            return countries;
        }

        const popularIds = new Set(this.popularCountries().map((country) => country.id));

        return countries.filter((country) => !popularIds.has(country.id));
    },
    interactiveCountries() {
        if (this.hasQuery()) {
            return this.filteredCountries();
        }

        return [
            ...this.popularCountries(),
            ...this.remainingCountries(),
        ];
    },
    selectedCountry() {
        return this.countries.find((country) => String(country.id) === String(this.selectedCountryId || '')) || null;
    },
    optionId(country) {
        return `dashboard-country-option-${Number(country?.id ?? 0)}`;
    },
    activeCountry() {
        const countries = this.interactiveCountries();

        if (countries.length === 0) {
            return null;
        }

        return countries.find((country) => country.id === Number(this.activeCountryId)) || countries[0];
    },
    activeOptionId() {
        const country = this.activeCountry();

        return country ? this.optionId(country) : '';
    },
    isSelectedCountry(country) {
        return String(country?.id ?? '') === String(this.selectedCountryId || '');
    },
    isSuggestedCountry(country) {
        return String(country?.id ?? '') === String(this.suggestedCountryId || '');
    },
    isActiveCountry(country) {
        return Number(country?.id ?? 0) === Number(this.activeCountry()?.id ?? 0);
    },
    syncActiveCountry(preferredId = null, { scroll = false } = {}) {
        const countries = this.interactiveCountries();

        if (countries.length === 0) {
            this.activeCountryId = 0;
            return;
        }

        const selectedId = Number(this.selectedCountryId || 0);
        const currentId = Number(this.activeCountryId || 0);
        const targetId = Number(preferredId ?? currentId ?? selectedId ?? 0);

        const nextCountry = countries.find((country) => country.id === targetId)
            || countries.find((country) => country.id === selectedId)
            || countries[0];

        this.activeCountryId = nextCountry.id;

        if (scroll) {
            this.queueActiveOptionScroll();
        }
    },
    setActiveCountryById(countryId) {
        this.syncActiveCountry(countryId);
    },
    moveActiveCountry(step) {
        const countries = this.interactiveCountries();

        if (countries.length === 0) {
            return;
        }

        const activeId = Number(this.activeCountry()?.id ?? 0);
        const currentIndex = Math.max(0, countries.findIndex((country) => country.id === activeId));
        const nextIndex = Math.max(0, Math.min(countries.length - 1, currentIndex + step));

        this.syncActiveCountry(countries[nextIndex].id, { scroll: true });
    },
    queueActiveOptionScroll() {
        if (this.activeOptionScrollFrame) {
            window.cancelAnimationFrame(this.activeOptionScrollFrame);
        }

        this.activeOptionScrollFrame = window.requestAnimationFrame(() => {
            this.activeOptionScrollFrame = 0;
            this.scrollActiveOptionIntoView();
        });
    },
    scrollActiveOptionIntoView() {
        this.$nextTick(() => {
            const container = this.$refs.countryScrollArea;
            const option = document.getElementById(this.activeOptionId());

            if (!(container instanceof HTMLElement) || !(option instanceof HTMLElement)) {
                return;
            }

            const optionTop = option.offsetTop;
            const optionBottom = optionTop + option.offsetHeight;
            const visibleTop = container.scrollTop;
            const visibleBottom = visibleTop + container.clientHeight;

            if (optionTop < visibleTop) {
                container.scrollTo({ top: Math.max(0, optionTop - 8) });
                return;
            }

            if (optionBottom > visibleBottom) {
                container.scrollTo({ top: Math.max(0, optionBottom - container.clientHeight + 8) });
            }
        });
    },
    handleSearchKeydown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            this.moveActiveCountry(1);
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            this.moveActiveCountry(-1);
            return;
        }

        if (event.key === 'Home') {
            event.preventDefault();

            const firstCountry = this.interactiveCountries()[0];
            if (firstCountry) {
                this.syncActiveCountry(firstCountry.id, { scroll: true });
            }

            return;
        }

        if (event.key === 'End') {
            event.preventDefault();

            const countries = this.interactiveCountries();
            const lastCountry = countries[countries.length - 1];

            if (lastCountry) {
                this.syncActiveCountry(lastCountry.id, { scroll: true });
            }

            return;
        }

        if (event.key === 'Enter') {
            const activeCountry = this.activeCountry();

            if (!activeCountry) {
                return;
            }

            event.preventDefault();
            this.selectCountry(activeCountry);
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            this.dismiss();
        }
    },
    focusableElements() {
        return focusableElementsWithin(this.$refs.dialogPanel);
    },
    handleTabKeydown(event) {
        if (!this.open) {
            return;
        }

        const elements = this.focusableElements();

        if (elements.length === 0) {
            return;
        }

        const activeElement = document.activeElement;
        const currentIndex = elements.indexOf(activeElement);

        if (event.shiftKey && currentIndex <= 0) {
            event.preventDefault();
            elements[elements.length - 1]?.focus();
            return;
        }

        if (!event.shiftKey && currentIndex === elements.length - 1) {
            event.preventDefault();
            elements[0]?.focus();
        }
    },
    selectCountry(country) {
        this.selectedCountryId = String(country?.id || '');
        this.activeCountryId = Number(country?.id || 0);
        this.error = '';
        this.focusSearch();
    },
    csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content || '';
    },
    requestHeaders() {
        return {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': this.csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };
    },
    saveDisabled() {
        return this.saving || !this.selectedCountryId || this.countries.length === 0;
    },
    async saveCountry() {
        if (this.saveDisabled()) {
            this.error = this.countries.length === 0 ? this.labels.unavailable : this.error;
            return;
        }

        this.saving = true;
        this.error = '';

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.saveUrl, {
                method: 'PATCH',
                headers: this.requestHeaders(),
                body: JSON.stringify({
                    country_id: Number(this.selectedCountryId),
                }),
            });

            if (!response.ok) {
                throw new Error(payload?.message || firstPayloadError(payload) || this.labels.saveFailed);
            }

            const profilePayload = payload?.data?.profile && typeof payload.data.profile === 'object'
                ? payload.data.profile
                : null;
            const countryPayload = payload?.data?.country && typeof payload.data.country === 'object'
                ? payload.data.country
                : profilePayload?.country || null;

            if (profilePayload) {
                this.profile = profilePayload;
            } else if (countryPayload) {
                this.profile = this.profile && typeof this.profile === 'object'
                    ? { ...this.profile, country: countryPayload }
                    : { country: countryPayload };
            }

            this.selectedCountryId = String(this.profile?.country?.id || this.selectedCountryId || '');
            this.syncActiveCountry();
            this.clearDismissed();
            this.helpOpen = false;
            this.open = false;
            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'success',
                    message: payload?.message || this.labels.saved,
                },
            }));
            window.dispatchEvent(new CustomEvent('profile-updated', {
                detail: {
                    profile: this.profile,
                },
            }));
        } catch (error) {
            this.error = error?.message || this.labels.saveFailed;
            this.focusSearch();
        } finally {
            this.saving = false;
        }
    },
});

window.signinForm = (config = {}) => ({
    submitLabel: config.submitLabel ?? '',
    submittingLabel: config.submittingLabel ?? config.submitLabel ?? '',
    retryAfterLabel: config.retryAfterLabel ?? ':time',
    secondsLabel: config.secondsLabel ?? 'sec',
    minutesLabel: config.minutesLabel ?? 'min',
    throttleUntil: Number(config.throttleUntil ?? 0) * 1000,
    now: Date.now(),
    submitting: false,
    timer: null,
    init() {
        this.$el?.addEventListener('recaptcha:error', () => {
            this.submitting = false;
        });

        if (this.isCoolingDown()) {
            this.startTimer();
        }
    },
    startTimer() {
        if (this.timer) {
            window.clearInterval(this.timer);
        }

        this.timer = window.setInterval(() => {
            this.now = Date.now();

            if (!this.isCoolingDown() && this.timer) {
                window.clearInterval(this.timer);
                this.timer = null;
            }
        }, 1000);
    },
    remainingSeconds() {
        return Math.max(0, Math.ceil((this.throttleUntil - this.now) / 1000));
    },
    isCoolingDown() {
        return this.remainingSeconds() > 0;
    },
    isDisabled() {
        return this.submitting || this.isCoolingDown();
    },
    formatRemaining() {
        const seconds = this.remainingSeconds();

        if (seconds >= 60) {
            return `${Math.ceil(seconds / 60)} ${this.minutesLabel}`;
        }

        return `${seconds} ${this.secondsLabel}`;
    },
    buttonText() {
        if (this.isCoolingDown()) {
            return this.retryAfterLabel.replace(':time', this.formatRemaining());
        }

        return this.submitting ? this.submittingLabel : this.submitLabel;
    },
    submit(event) {
        this.now = Date.now();

        if (this.isCoolingDown()) {
            event.preventDefault();
            return;
        }

        this.submitting = true;
    },
});

window.signupForm = (msgs = {}, config = {}) => ({
    msgs,
    emailDomains: config.emailDomains ?? [],
    singleTldDomains: config.singleTldDomains ?? {},
    realEmailLabels: config.realEmailLabels ?? [],
    emailSuggestion: '',
    suggestionShownFor: '',
    submitLabel: config.submitLabel ?? '',
    submittingLabel: config.submittingLabel ?? config.submitLabel ?? '',
    showPassword: false,
    showPassword2: false,
    form: {
        name: '',
        username: '',
        email: '',
        password: '',
        password2: '',
    },
    submitting: false,
    errors: {
        name: '',
        username: '',
        email: '',
        password: '',
        password2: '',
    },
    touched: {
        name: false,
        username: false,
        email: false,
        password: false,
        password2: false,
    },
    init() {
        this.$el?.addEventListener('recaptcha:error', () => {
            this.submitting = false;
        });

        this.syncFromDom();

        this.$nextTick(() => this.syncFromDom());
        [100, 500, 1000].forEach((delay) => {
            window.setTimeout(() => this.syncFromDom(), delay);
        });
        window.addEventListener('pageshow', () => this.syncFromDom());
    },
    _val(id) {
        return this.form[id] ?? '';
    },
    _domVal(id) {
        return document.getElementById(id)?.value ?? '';
    },
    syncField(id) {
        if (Object.prototype.hasOwnProperty.call(this.form, id)) {
            this.form[id] = this._domVal(id);
        }
    },
    _m(key) {
        return this.msgs[key] ?? key;
    },
    _vName(v) {
        if (!v.trim()) return this._m('name_required');
        if (v.trim().length > 120) return this._m('name_max');
        return '';
    },
    _vUsername(v) {
        const t = v.trim();
        if (!t) return this._m('username_required');
        if (t.length < 3) return this._m('username_min');
        if (t.length > 32) return this._m('username_max');
        if (!/^(?![0-9])[A-Za-z0-9_]+$/.test(t)) return this._m('username_format');
        return '';
    },
    _vEmail(v) {
        if (!v.trim()) return this._m('email_required');
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim())) return this._m('email_format');
        return '';
    },
    _vPassword(v) {
        if (!v) return this._m('password_required');
        if (v.length < 8) return this._m('password_min');
        if (!/\p{L}/u.test(v)) return this._m('password_letter');
        if (!/\p{N}/u.test(v)) return this._m('password_number');
        return '';
    },
    _vPassword2(v2, v1) {
        if (!v2) return this._m('password2_required');
        if (v2 !== v1) return this._m('password2_match');
        return '';
    },
    onNameInput() {
        this.touched.name = true;
        this.syncField('name');
        this.errors.name = this._vName(this._val('name'));
    },
    onUsernameInput() {
        this.touched.username = true;
        this.syncField('username');
        // Force the username to lower-case as the user types so the visible value
        // matches what is stored (usernames are always lower-cased server-side).
        this.form.username = String(this.form.username ?? '').toLowerCase();
        this.errors.username = this._vUsername(this._val('username'));
    },
    onEmailInput() {
        this.touched.email = true;
        this.syncField('email');
        this.errors.email = this._vEmail(this._val('email'));
        this.emailSuggestion = this.errors.email ? '' : this._suggestEmail(this._val('email'));
        if (this.emailSuggestion) this.suggestionShownFor = this._val('email').trim().toLowerCase();
    },
    applyEmailSuggestion() {
        if (!this.emailSuggestion) return;
        this.form.email = this.emailSuggestion;
        this.emailSuggestion = '';
        this.errors.email = this._vEmail(this.form.email);
    },
    _suggestEmail(value) {
        const email = String(value || '').trim().toLowerCase();
        const at = email.lastIndexOf('@');
        if (at <= 0) return '';
        const local = email.slice(0, at);
        const domain = email.slice(at + 1);
        const dot = domain.indexOf('.');
        const label = dot === -1 ? domain : domain.slice(0, dot);
        const tld = dot === -1 ? '' : domain.slice(dot + 1);
        if (!label || this.emailDomains.includes(domain)) return '';
        if (this.singleTldDomains[label]) return `${local}@${this.singleTldDomains[label]}`;
        if (this.realEmailLabels.includes(label)) return '';
        for (const candidate of this.emailDomains) {
            const [candidateLabel, candidateTld] = candidate.split(/\.(.+)/);
            const distance = this._editDistance(label, candidateLabel);
            if (distance === 0 || distance > 2) continue;
            if (tld === candidateTld || this.singleTldDomains[candidateLabel]) return `${local}@${candidate}`;
        }
        return '';
    },
    _editDistance(a, b) {
        const row = Array.from({ length: b.length + 1 }, (_, i) => i);
        for (let i = 1; i <= a.length; i += 1) {
            let previous = row[0];
            row[0] = i;
            for (let j = 1; j <= b.length; j += 1) {
                const current = row[j];
                row[j] = Math.min(row[j] + 1, row[j - 1] + 1, previous + (a[i - 1] === b[j - 1] ? 0 : 1));
                previous = current;
            }
        }
        return row[b.length];
    },
    onPasswordInput() {
        this.touched.password = true;
        this.syncField('password');
        this.errors.password = this._vPassword(this._val('password'));
        if (this.touched.password2) {
            this.syncField('password2');
            this.errors.password2 = this._vPassword2(this._val('password2'), this._val('password'));
        }
    },
    onPassword2Input() {
        this.touched.password2 = true;
        this.syncField('password2');
        this.errors.password2 = this._vPassword2(this._val('password2'), this._val('password'));
    },
    syncFromDom() {
        this.form.name = this._domVal('name');
        this.form.username = this._domVal('username');
        this.form.email = this._domVal('email');
        this.form.password = this._domVal('password');
        this.form.password2 = this._domVal('password2');
    },
    canSubmit() {
        return !this.submitting
            && this._val('name').trim() !== ''
            && this._val('username').trim() !== ''
            && this._val('email').trim() !== ''
            && this._val('password') !== ''
            && this._val('password2') !== '';
    },
    validate(event) {
        this.syncFromDom();
        Object.keys(this.touched).forEach((key) => {
            this.touched[key] = true;
        });
        this.errors.name = this._vName(this._val('name'));
        this.errors.username = this._vUsername(this._val('username'));
        this.errors.email = this._vEmail(this._val('email'));
        this.errors.password = this._vPassword(this._val('password'));
        this.errors.password2 = this._vPassword2(this._val('password2'), this._val('password'));
        if (Object.values(this.errors).some(Boolean)) {
            event.preventDefault();
            return;
        }

        this.submitting = true;
    },
});

if (!window.__googleRedirectHandlerBound) {
    window.__googleRedirectHandlerBound = true;

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-google-redirect]');

        if (!trigger) {
            return;
        }

        const url = String(trigger.getAttribute('data-google-redirect-url') || '').trim();

        if (url === '') {
            return;
        }

        event.preventDefault();

        if (trigger.disabled || trigger.getAttribute('aria-disabled') === 'true') {
            return;
        }

        window.location.assign(url);
    });
}

const normalizeBuilderType = (type) => {
    if (type === 'yes_no' || type === 'true_false') {
        return 'yes_no';
    }

    return 'test';
};

const builderUuid = () => {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }

    return `q-${Date.now()}-${Math.random().toString(16).slice(2)}`;
};

const questionMediaId = (question) => {
    const tempMediaId = String(question?.temp_image_id || '').trim();

    if (tempMediaId !== '') {
        return tempMediaId;
    }

    return question?.remove_image ? '' : String(question?.existing_media_id || '').trim();
};

const questionHoldsMedia = (question, mediaId) => mediaId !== ''
    && (String(question?.temp_image_id || '') === mediaId || String(question?.existing_media_id || '') === mediaId);

const questionHoldsPreviewUrl = (question, url) => url !== ''
    && (question?.imageLocalPreviewUrl === url || question?.imagePreviewUrl === url);

const otherQuestions = (questions, question) => (Array.isArray(questions) ? questions : [])
    .filter((other) => other && other !== question);

const mediaHeldByOtherQuestion = (questions, question, mediaId) => otherQuestions(questions, question)
    .some((other) => questionHoldsMedia(other, mediaId));

const releaseQuestionPreviewUrl = (questions, question) => {
    const localPreviewUrl = String(question?.imageLocalPreviewUrl || '');

    if (question) {
        question.imageLocalPreviewUrl = '';
    }

    if (localPreviewUrl !== '' && !otherQuestions(questions, question).some((other) => questionHoldsPreviewUrl(other, localPreviewUrl))) {
        revokeObjectUrl(localPreviewUrl);
    }
};

const releaseSharedQuestionMedia = (questions, question, deleteMedia) => {
    if (!question) {
        return '';
    }

    const mediaId = String(question.temp_image_id || '');
    const ownSavedMedia = mediaId !== '' && String(question.existing_media_id || '') === mediaId;

    releaseQuestionPreviewUrl(questions, question);
    question.temp_image_id = '';

    if (mediaId !== '' && !ownSavedMedia && !mediaHeldByOtherQuestion(questions, question, mediaId)) {
        void deleteMedia(mediaId);
    }

    return mediaId;
};

const questionImageReuse = (config) => ({
    imageReuseEnabled: config?.enabled === true,
    imageReuseAppliedLabel: String(config?.applied || ''),
    imageReuseLabels: {
        hasImage: String(config?.hasImage || ''),
        noImage: String(config?.noImage || ''),
    },
    imageReuse: {
        open: false,
        sourceKey: '',
        selected: [],
        onlyWithoutImage: false,
    },
    imageReuseSource() {
        const key = this.imageReuse.sourceKey;

        return key === '' ? null : (this.questions.find((question) => this.imageReuseKey(question) === key) || null);
    },
    // Every candidate of the source question, filter or no filter: the selection
    // and the replace warning are counted against this list, never against the
    // visible one, or a filter would silently drop ticked rows (F22).
    imageReuseAllRows() {
        const source = this.imageReuseSource();

        return source ? this.imageReuseCandidates(source) : [];
    },
    imageReuseRows() {
        const rows = this.imageReuseAllRows();

        return this.imageReuse.onlyWithoutImage
            ? rows.filter((row) => !this.questionHasImage(row))
            : rows;
    },
    imageReuseHiddenCount() {
        return this.imageReuseAllRows().length - this.imageReuseRows().length;
    },
    toggleImageReuseFilter() {
        this.imageReuse.onlyWithoutImage = !this.imageReuse.onlyWithoutImage;
    },
    imageReuseRowState(row) {
        if (row?.imageUploading) {
            return String(this.labels?.imageUploading || '');
        }

        return this.questionHasImage(row)
            ? String(this.imageReuseLabels?.hasImage || '')
            : String(this.imageReuseLabels?.noImage || '');
    },
    canReuseImage(question) {
        return this.imageReuseEnabled
            && this.imageReuseUploadReady()
            && Boolean(question)
            && this.questionHasImage(question)
            && !question.imageUploading
            && !question.imageError
            && questionMediaId(question) !== ''
            && this.imageReuseSourceReady(question)
            && this.imageReuseCandidates(question).length > 0;
    },
    openImageReuse(question) {
        if (!this.canReuseImage(question)) {
            return;
        }

        this.imageReuse = {
            open: true,
            sourceKey: this.imageReuseKey(question),
            selected: this.imageReuseCandidates(question)
                .filter((row) => !row.imageUploading && !this.questionHasImage(row))
                .map((row) => this.imageReuseKey(row)),
            onlyWithoutImage: false,
        };
    },
    closeImageReuse() {
        if (!this.imageReuse.open) {
            return;
        }

        this.imageReuse = {
            open: false,
            sourceKey: '',
            selected: [],
            onlyWithoutImage: false,
        };
    },
    imageReuseRowSelected(row) {
        return this.imageReuse.selected.includes(this.imageReuseKey(row));
    },
    toggleImageReuseRow(row, checked = null) {
        if (!row || row.imageUploading) {
            return;
        }

        const key = this.imageReuseKey(row);
        const selected = this.imageReuse.selected.filter((value) => value !== key);
        const shouldSelect = checked === null ? !this.imageReuse.selected.includes(key) : Boolean(checked);

        this.imageReuse.selected = shouldSelect ? [...selected, key] : selected;
    },
    selectAllImageReuseRows() {
        const visible = this.imageReuseRows()
            .filter((row) => !row.imageUploading)
            .map((row) => this.imageReuseKey(row));

        this.imageReuse.selected = Array.from(new Set([...this.imageReuse.selected, ...visible]));
    },
    imageReuseSelectedRows() {
        return this.imageReuseAllRows().filter((row) => !row.imageUploading && this.imageReuseRowSelected(row));
    },
    imageReuseReplaceCount() {
        const mediaId = questionMediaId(this.imageReuseSource());

        return this.imageReuseSelectedRows()
            .filter((row) => this.questionHasImage(row) && questionMediaId(row) !== mediaId)
            .length;
    },
    imageReuseRowPrompt(row) {
        return String(this.imageReusePromptText(row) || '').replace(/\s+/g, ' ').trim();
    },
    imageReuseRowPreview(row) {
        return this.questionHasImage(row) ? String(row?.imagePreviewUrl || '') : '';
    },
    imageSharedCount(question) {
        if (!this.imageReuseEnabled) {
            return 0;
        }

        const mediaId = questionMediaId(question);

        if (mediaId === '') {
            return 0;
        }

        const holders = this.questions.filter((other) => questionMediaId(other) === mediaId).length;

        return holders > 1 ? holders : 0;
    },
    applyImageReuse() {
        const source = this.imageReuseSource();
        const mediaId = questionMediaId(source);
        const targets = this.imageReuseSelectedRows();

        if (!source || mediaId === '' || targets.length === 0) {
            return;
        }

        targets.forEach((target) => {
            if (questionMediaId(target) !== mediaId) {
                this.releaseQuestionMedia(target);
            }

            target.temp_image_id = mediaId;
            target.imageLocalPreviewUrl = String(source.imageLocalPreviewUrl || '');
            target.imageServerPreviewUrl = String(source.imageServerPreviewUrl || '');
            target.imagePreviewUrl = String(source.imagePreviewUrl || source.imageServerPreviewUrl || '');
            target.imageName = String(source.imageName || '');
            target.remove_image = false;
            target.imageError = '';
            this.afterImageReuseTarget(target);
        });

        this.closeImageReuse();
        this.afterImageReuse();

        const message = this.imageReuseAppliedLabel.replace(':count', String(targets.length));

        if (message.trim() !== '') {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'success',
                    message: message.trim(),
                },
            }));
        }
    },
});

const GAME_BUILDER_DRAFT_VERSION = 2;
const GAME_BUILDER_DRAFT_MAX_AGE_MS = 1000 * 60 * 60 * 24 * 7;
const GAME_BUILDER_TEMP_MEDIA_MAX_AGE_MS = 1000 * 60 * 60 * 24;
const DRAFT_WRITE_SUBMIT_WAIT_MS = 3000;

const gameDraftEndpointUrl = (value) => {
    try {
        const url = new URL(String(value || ''), window.location.origin);
        const path = url.pathname.replace(/\/+$/, '');

        if (url.origin !== window.location.origin || !path.endsWith('/games/drafts')) {
            return '';
        }

        return url.toString();
    } catch (_) {
        return '';
    }
};

window.gameContentBuilder = (config = {}) => ({
    min: Math.max(1, Number(config.min) || 1),
    // The save floor is `min`; the builder opens with one slot and a row can be
    // deleted down to one (O-370). One number carried all three before.
    openSlots: 1,
    removeFloor: 1,
    max: Number(config.max ?? 100),
    // `.v1` is the key generation, not the payload schema version: schema
    // changes are handled by the `v` field (GAME_BUILDER_DRAFT_VERSION), which
    // discards stale drafts in place. Bumping the key would orphan every
    // in-progress draft instead, so it stays put.
    draftKey: String(config.draftKey || 'edugames:builder:game-content:draft'),
    draftSyncUrl: gameDraftEndpointUrl(config.draftSyncUrl),
    draftLoadUrl: gameDraftEndpointUrl(config.draftLoadUrl),
    draftClearUrl: gameDraftEndpointUrl(config.draftClearUrl),
    draftServerDebounceMs: Math.max(1000, Number(config.draftServerDebounceMs ?? 7000)),
    contentSetUuid: config.contentSetUuid ? String(config.contentSetUuid) : '',
    revision: String(config.revision ?? ''),
    draftRevision: String(config.draftRevision ?? config.revision ?? ''),
    savedVersion: config.savedVersion === true,
    uploadUrl: String(config.imageUploadUrl || ''),
    coverUploadUrl: String(config.coverUploadUrl || ''),
    tempMediaDeleteUrlTemplate: String(config.tempMediaDeleteUrlTemplate || ''),
    mediaStateUrlTemplate: String(config.mediaStateUrlTemplate || ''),
    imageMaxKb: Math.max(1, Number(config.imageMaxKb || 10240)),
    coverMaxKb: Math.max(1, Number(config.coverMaxKb || config.imageMaxKb || 10240)),
    labels: config.labels || {},
    ...questionImageReuse(config.imageReuse),
    activeType: 'test',
    savedLabel: '',
    savedTimer: null,
    previewModal: {
        open: false,
        url: '',
        name: '',
    },
    coverPreviewUrl: '',
    coverMediaId: '',
    existingCoverMediaId: '',
    existingCoverPreviewUrl: '',
    coverIsTemporary: false,
    hasExistingCover: false,
    removeCover: false,
    coverUploading: false,
    coverProcessing: false,
    coverError: '',
    submissionAttempted: false,
    revealedKey: '',
    serverErrors: [],
    touchedFields: {
        title: false,
        description: false,
        language: false,
        grade: false,
        subject: false,
    },
    initialGradeId: '',
    initialGradeIds: [],
    initialSubjectId: '',
    initialSnapshot: '',
    isSubmitting: false,
    submitHeldForServerDraft: false,
    userInteractedSinceInit: false,
    serverDraftTimer: null,
    serverDraftRequestId: 0,
    serverDraftWrites: new Set(),
    serverDraftSuperseded: false,
    pendingServerDraftPayload: null,
    pendingServerDraftSignature: '',
    lastServerDraftSignature: '',
    restoreDraftEnabled: config.restoreDraft !== false,
    allowDraftRestoreOnSeed: config.allowDraftRestoreOnSeed === true,
    subjects: [],
    form: {
        game_key: 'tug_of_war',
        title: '',
        description: '',
        language: document.documentElement.lang || 'uz',
        grade_id: '',
        grade_ids: [],
        grade_other: '',
        subject_id: '',
        visibility: 'public',
    },
    gradeOtherOpen: false,
    gradeOtherDraft: '',
    questions: [],
    letters: ['A', 'B', 'C', 'D', 'E', 'F'],
    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.isSubmitting = false;
                this.submitHeldForServerDraft = false;
            }
        });
        this.subjects = this.normalizeSubjects(config.subjects || []);
        this.applyInitial(config.initial || {});

        this.questions = this.questions.map((question) => this.normalizeQuestion(question));
        this.ensureMinimumQuestions();
        this.syncSubjectSelection();
        const questionWithImageError = this.questions.find((question) => question.imageError);
        this.activeType = this.builderType((questionWithImageError || this.questions[0])?.type || this.activeType);
        this.syncSubjectSelectElement();
        this.captureInitialSnapshot();

        const restored = this.restoreDraft();
        if (restored) {
            this.questions = this.questions.map((question) => this.normalizeQuestion(question));
            this.ensureMinimumQuestions();
            this.syncSubjectSelection();
            this.activeType = this.builderType(this.questions[0]?.type || this.activeType);
            this.syncSubjectSelectElement();
        }

        void this.restoreServerDraft(restored);
        this.initServerErrors();

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                this.flushServerDraft({ keepalive: true });
            }
        });

        window.addEventListener('beforeunload', (event) => {
            if (this.isSubmitting || !this.hasPendingChanges()) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        });
    },
    applyInitial(initial) {
        this.form = {
            ...this.form,
            game_key: String(initial.game_key || this.form.game_key || 'tug_of_war'),
            title: String(initial.title || ''),
            description: String(initial.description || ''),
            language: String(initial.language || this.form.language || 'uz'),
            grade_id: initial.grade_id ? String(initial.grade_id) : '',
            grade_ids: this.normalizeGradeIds(initial.grade_ids || (initial.grade_id ? [initial.grade_id] : [])),
            grade_other: String(initial.grade_other || '').trim(),
            subject_id: initial.subject_id ? String(initial.subject_id) : '',
            visibility: initial.visibility === 'private' ? 'private' : 'public',
        };
        this.syncPrimaryGrade();
        this.initialGradeId = this.form.grade_id;
        this.initialGradeIds = this.selectedGradeIds();
        this.initialSubjectId = this.form.subject_id;
        this.coverPreviewUrl = String(initial.coverPreviewUrl || '');
        this.coverMediaId = initial.coverMediaId ? String(initial.coverMediaId) : '';
        this.existingCoverMediaId = initial.existingCoverMediaId ? String(initial.existingCoverMediaId) : '';
        this.existingCoverPreviewUrl = String(initial.existingCoverPreviewUrl || '');
        this.coverIsTemporary = Boolean(initial.coverIsTemporary);
        this.hasExistingCover = Boolean(initial.hasExistingCover || this.existingCoverMediaId || this.existingCoverPreviewUrl);
        this.removeCover = Boolean(initial.removeCover);
        this.coverUploading = false;
        this.coverError = '';

        const questions = this.objectValues(initial.questions);
        if (questions.length > 0) {
            this.questions = questions.map((question) => this.normalizeQuestion(question));
        }
    },
    restoreDraft() {
        if (!this.draftKey || !this.restoreDraftEnabled) {
            return false;
        }

        if (!this.allowDraftRestoreOnSeed && this.hasSeedContent()) {
            return false;
        }

        const draft = this.readDraftPayload();
        if (!draft) {
            return false;
        }

        this.applyDraftPayload(draft);

        return draft;
    },
    leaveSavedVersion() {
        if (!this.savedVersion) {
            return;
        }

        this.savedVersion = false;
        window.history?.replaceState?.(window.history.state, '', window.location.pathname);
    },
    persistDraft() {
        if (!this.draftKey) return;

        this.leaveSavedVersion();

        const payload = this.buildPersistedDraftPayload();

        try {
            const serialized = JSON.stringify(payload);
            if (serialized.length > 200000) {
                this.removeDraftPayload();
                return;
            }
            localStorage.setItem(this.draftKey, serialized);
            this.savedLabel = this.labels.draftSaved || '';

            if (this.savedTimer) {
                window.clearTimeout(this.savedTimer);
            }

            this.savedTimer = window.setTimeout(() => {
                this.savedLabel = '';
                this.savedTimer = null;
            }, 2200);
        } catch (_) {
            // Storage can be unavailable in private or restricted browser modes.
        }

        this.userInteractedSinceInit = true;
        this.scheduleServerDraftPersist(payload);
    },
    clearDraft() {
        this.purgeCurrentTemporaryMedia();
        this.removeDraftPayload();
        this.clearServerDraft();
        revokeObjectUrl(this.coverPreviewUrl);

        this.form = {
            title: '',
            description: '',
            game_key: this.form.game_key || 'tug_of_war',
            language: document.documentElement.lang || 'uz',
            grade_id: '',
            grade_ids: [],
            subject_id: '',
            visibility: 'public',
        };
        this.initialGradeId = '';
        this.initialGradeIds = [];
        this.initialSubjectId = '';
        this.coverPreviewUrl = '';
        this.coverMediaId = '';
        this.existingCoverMediaId = '';
        this.existingCoverPreviewUrl = '';
        this.coverIsTemporary = false;
        this.hasExistingCover = false;
        this.removeCover = false;
        this.coverUploading = false;
        this.coverError = '';
        this.questions = [];
        this.pendingServerDraftPayload = null;
        this.pendingServerDraftSignature = '';
        this.lastServerDraftSignature = '';
        this.ensureMinimumQuestions();
        this.activeType = this.builderType('test');
        this.savedLabel = '';
        this.closePreview();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.captureInitialSnapshot();

        const coverInput = document.getElementById('cover_image');
        if (coverInput) {
            coverInput.value = '';
        }
    },
    buildPersistedDraftPayload() {
        return {
            ...this.buildDraftPayload(),
            updatedAt: new Date().toISOString(),
        };
    },
    readDraftPayload() {
        try {
            const raw = readMigrated(this.draftKey);
            if (!raw) {
                return null;
            }

            const draft = JSON.parse(raw);
            if (!draft || typeof draft !== 'object') {
                this.removeDraftPayload();
                return null;
            }

            if (Number(draft.v || 0) !== GAME_BUILDER_DRAFT_VERSION) {
                this.removeDraftPayload();
                return null;
            }

            const ageMs = this.draftAgeMs(draft.updatedAt);
            if (ageMs === null || ageMs > GAME_BUILDER_DRAFT_MAX_AGE_MS) {
                this.removeDraftPayload();
                return null;
            }

            const draftGameKey = String(draft.gameKey || draft.form?.game_key || '').trim();
            if (draftGameKey !== '' && draftGameKey !== String(this.form.game_key || '').trim()) {
                this.removeDraftPayload();
                return null;
            }

            let shouldRewrite = false;
            if (ageMs > GAME_BUILDER_TEMP_MEDIA_MAX_AGE_MS) {
                this.pruneExpiredTemporaryDraftMedia(draft);
                shouldRewrite = true;
            }

            if (shouldRewrite) {
                localStorage.setItem(this.draftKey, JSON.stringify(draft));
            }

            return draft;
        } catch (_) {
            this.removeDraftPayload();
            return null;
        }
    },
    draftAgeMs(updatedAt) {
        const timestamp = Date.parse(String(updatedAt || ''));
        if (!Number.isFinite(timestamp)) {
            return null;
        }

        return Math.max(0, Date.now() - timestamp);
    },
    pruneExpiredTemporaryDraftMedia(draft) {
        if (draft?.cover?.isTemporary) {
            draft.cover = {
                ...draft.cover,
                previewUrl: '',
                mediaId: '',
                isTemporary: false,
                remove: false,
            };
        }

        if (Array.isArray(draft?.questions)) {
            const savedMediaIds = new Set(draft.questions
                .map((question) => String(question?.existing_media_id || ''))
                .filter((mediaId) => mediaId !== ''));

            draft.questions = draft.questions.map((question) => (savedMediaIds.has(String(question?.temp_image_id || '')) ? question : {
                ...question,
                imagePreviewUrl: question?.temp_image_id
                    ? String(question?.existingImagePreviewUrl || question?.existing_image_preview_url || '')
                    : String(question?.imageServerPreviewUrl || question?.imagePreviewUrl || ''),
                imageServerPreviewUrl: question?.temp_image_id
                    ? String(question?.existingImagePreviewUrl || question?.existing_image_preview_url || '')
                    : String(question?.imageServerPreviewUrl || question?.imagePreviewUrl || ''),
                imageName: question?.temp_image_id
                    ? String(question?.existingImageName || question?.existing_image_name || '')
                    : String(question?.imageName || ''),
                temp_image_id: '',
                remove_image: question?.temp_image_id ? false : Boolean(question?.remove_image),
                options: Array.isArray(question?.options)
                    ? question.options.map((option) => (option?.temp_image_id ? {
                        ...option,
                        imageName: '',
                        imagePreviewUrl: '',
                        imageServerPreviewUrl: '',
                        temp_image_id: '',
                        remove_image: false,
                    } : option))
                    : question?.options,
            }));
        }
    },
    removeDraftPayload() {
        if (!this.draftKey) return;

        try {
            localStorage.removeItem(this.draftKey);
        } catch (_) {
            // ignore
        }
    },
    async restoreServerDraft(localDraft = null) {
        if (!this.restoreDraftEnabled || !this.draftLoadUrl) {
            return;
        }

        if (!this.allowDraftRestoreOnSeed && this.hasSeedContent()) {
            return;
        }

        const requestId = this.serverDraftRequestId + 1;
        this.serverDraftRequestId = requestId;

        try {
            const url = new URL(this.draftLoadUrl, window.location.origin);
            url.searchParams.set('game_key', String(this.form.game_key || ''));

            if (this.contentSetUuid) {
                url.searchParams.set('content_set_uuid', this.contentSetUuid);
            }

            const { response, payload } = await requestJsonWithSessionRecovery(url.toString(), {
                method: 'GET',
                headers: {
                    Accept: 'application/json',
                },
            });

            if (!response.ok || this.serverDraftRequestId !== requestId || this.userInteractedSinceInit) {
                return;
            }

            const serverDraft = payload?.data?.payload;
            if (!serverDraft || typeof serverDraft !== 'object') {
                return;
            }

            // Server drafts expire on the same schedule as local ones. Discard stale
            // payloads, and strip temporary media that the hourly server-side prune has
            // already deleted, so we never restore a preview pointing at a dead asset.
            const serverAgeMs = this.draftAgeMs(serverDraft.updatedAt);
            if (serverAgeMs === null || serverAgeMs > GAME_BUILDER_DRAFT_MAX_AGE_MS) {
                return;
            }
            if (serverAgeMs > GAME_BUILDER_TEMP_MEDIA_MAX_AGE_MS) {
                this.pruneExpiredTemporaryDraftMedia(serverDraft);
            }

            const preferredDraft = this.preferredDraftPayload(localDraft, serverDraft);
            if (preferredDraft !== serverDraft) {
                return;
            }

            this.applyDraftPayload(serverDraft);
            this.writeDraftPayload(serverDraft);
            this.lastServerDraftSignature = this.draftPayloadSignature(serverDraft);
            this.pendingServerDraftPayload = null;
            this.pendingServerDraftSignature = '';
            this.captureInitialSnapshot();
        } catch (_) {
            // Keep local draft fallback when server draft is unavailable.
        }
    },
    preferredDraftPayload(localDraft, serverDraft) {
        if (!localDraft) {
            return serverDraft;
        }

        const localAge = this.draftAgeMs(localDraft?.updatedAt);
        const serverAge = this.draftAgeMs(serverDraft?.updatedAt);

        if (localAge === null) {
            return serverDraft;
        }

        if (serverAge === null) {
            return localDraft;
        }

        return serverAge <= localAge ? serverDraft : localDraft;
    },
    applyDraftPayload(draft) {
        this.revision = String(draft.revision ?? '');
        this.draftRevision = this.revision;
        this.form = {
            ...this.form,
            ...(draft.form || {}),
            grade_id: draft.form?.grade_id ? String(draft.form.grade_id) : '',
            grade_ids: this.normalizeGradeIds(draft.form?.grade_ids || (draft.form?.grade_id ? [draft.form.grade_id] : [])),
            subject_id: draft.form?.subject_id ? String(draft.form.subject_id) : '',
            visibility: draft.form?.visibility === 'private' ? 'private' : 'public',
        };
        this.syncPrimaryGrade();
        this.coverPreviewUrl = String(draft.cover?.previewUrl || this.coverPreviewUrl || '');
        this.coverMediaId = draft.cover?.mediaId ? String(draft.cover.mediaId) : '';
        this.existingCoverMediaId = draft.cover?.existingMediaId ? String(draft.cover.existingMediaId) : this.existingCoverMediaId;
        this.existingCoverPreviewUrl = String(draft.cover?.existingPreviewUrl || this.existingCoverPreviewUrl || '');
        this.coverIsTemporary = Boolean(draft.cover?.isTemporary);
        this.hasExistingCover = Boolean(draft.cover?.hasExistingCover);
        this.removeCover = Boolean(draft.cover?.remove);
        this.questions = this.objectValues(draft.questions).map((question) => this.normalizeQuestion(question));
        this.questions = this.questions.map((question) => this.normalizeQuestion(question));
        this.ensureMinimumQuestions();
        this.activeType = this.builderType(this.questions[0]?.type || this.activeType);
        this.savedLabel = '';
        this.initialGradeId = this.form.grade_id;
        this.initialGradeIds = this.selectedGradeIds();
        this.initialSubjectId = this.form.subject_id;
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
    },
    writeDraftPayload(payload) {
        if (!this.draftKey) {
            return;
        }

        try {
            localStorage.setItem(this.draftKey, JSON.stringify(payload));
        } catch (_) {
            // ignore
        }
    },
    draftPayloadSignature(payload = null) {
        const source = payload && typeof payload === 'object'
            ? payload
            : this.buildDraftPayload();

        const normalized = { ...source };
        delete normalized.updatedAt;

        return JSON.stringify(normalized);
    },
    scheduleServerDraftPersist(payload) {
        if (!this.draftSyncUrl || this.serverDraftSuperseded) {
            return;
        }

        const signature = this.draftPayloadSignature(payload);
        if (signature === this.lastServerDraftSignature) {
            return;
        }

        this.pendingServerDraftPayload = payload;
        this.pendingServerDraftSignature = signature;

        if (this.serverDraftTimer) {
            window.clearTimeout(this.serverDraftTimer);
        }

        this.serverDraftTimer = window.setTimeout(() => {
            this.serverDraftTimer = null;
            void this.persistDraftToServer(this.pendingServerDraftPayload || payload);
        }, this.draftServerDebounceMs);
    },
    stopServerDraftSync(message) {
        if (this.serverDraftSuperseded) {
            return;
        }

        this.serverDraftSuperseded = true;
        window.clearTimeout(this.serverDraftTimer);
        this.serverDraftTimer = null;
        this.pendingServerDraftPayload = null;
        this.pendingServerDraftSignature = '';
        this.notify(this.labels.draftSuperseded || message, 'warning');
    },
    async persistDraftToServer(payload, options = {}) {
        if (!this.draftSyncUrl || this.isSubmitting || this.serverDraftSuperseded) {
            return;
        }

        const signature = this.draftPayloadSignature(payload);
        if (!options.force && signature === this.lastServerDraftSignature) {
            return;
        }

        const write = requestJsonWithSessionRecovery(this.draftSyncUrl, {
            method: 'PUT',
            keepalive: options.keepalive === true,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({
                game_key: this.form.game_key,
                content_set_uuid: this.contentSetUuid || null,
                payload,
            }),
        }, { onCsrfMismatch: 'refresh' });
        this.serverDraftWrites.add(write);

        try {
            const { response, payload: responsePayload } = await write;

            if (response.status === 409) {
                this.stopServerDraftSync(responsePayload?.message);
            } else if (response.ok) {
                this.lastServerDraftSignature = signature;
                if (this.pendingServerDraftSignature === signature) {
                    this.pendingServerDraftPayload = null;
                    this.pendingServerDraftSignature = '';
                }
            }
        } catch (_) {
            // Keep localStorage fallback when autosave request fails.
        } finally {
            this.serverDraftWrites.delete(write);
        }
    },
    flushServerDraft(options = {}) {
        if (!this.draftSyncUrl || this.isSubmitting || this.savedVersion || !this.hasPendingChanges()) {
            return;
        }

        if (this.serverDraftTimer) {
            window.clearTimeout(this.serverDraftTimer);
            this.serverDraftTimer = null;
        }

        const payload = this.buildPersistedDraftPayload();
        this.writeDraftPayload(payload);
        this.pendingServerDraftPayload = payload;
        this.pendingServerDraftSignature = this.draftPayloadSignature(payload);

        void this.persistDraftToServer(payload, options);
    },
    async clearServerDraft() {
        if (!this.draftClearUrl) {
            return;
        }

        try {
            const { response } = await requestJsonWithSessionRecovery(this.draftClearUrl, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({
                    game_key: this.form.game_key,
                    content_set_uuid: this.contentSetUuid || null,
                }),
            }, { onCsrfMismatch: 'reload' });

            if (response.ok) {
                this.pendingServerDraftPayload = null;
                this.pendingServerDraftSignature = '';
                this.lastServerDraftSignature = '';
            }
        } catch (_) {
            // ignore
        }
    },
    buildDraftPayload() {
        const safeForms = {
            title: String(this.form.title || '').slice(0, 150),
            description: String(this.form.description || '').slice(0, 1000),
            game_key: String(this.form.game_key || 'tug_of_war').slice(0, 40),
            language: String(this.form.language || 'uz').slice(0, 10),
            grade_id: this.primaryGradeId(),
            grade_ids: this.selectedGradeIds(),
            grade_other: this.gradeOtherLabel(),
            subject_id: String(this.form.subject_id || ''),
            visibility: this.form.visibility === 'private' ? 'private' : 'public',
        };

        const safeQuestions = this.questions.map((question) => ({
            id: String(question.id || ''),
            persistedId: question.persistedId ? String(question.persistedId) : '',
            type: String(question.type || 'test'),
            prompt: String(question.prompt || '').slice(0, 1000),
            correct_option: Number.isInteger(question.correct_option) ? question.correct_option : null,
            correct_bool: this.isBooleanSelection(question.correct_bool)
                ? (question.correct_bool === true || question.correct_bool === '1' || question.correct_bool === 1)
                : null,
            imageName: String(question.imageName || ''),
            imagePreviewUrl: String(question.imageServerPreviewUrl || question.imagePreviewUrl || ''),
            imageServerPreviewUrl: String(question.imageServerPreviewUrl || question.imagePreviewUrl || ''),
            existing_media_id: question.existing_media_id ? String(question.existing_media_id) : '',
            existingImageName: String(question.existingImageName || ''),
            existingImagePreviewUrl: String(question.existingImagePreviewUrl || ''),
            temp_image_id: question.temp_image_id ? String(question.temp_image_id) : '',
            remove_image: Boolean(question.remove_image),
            options: (question.options || []).map((opt) => ({
                text: String(opt.text || '').slice(0, 500),
                is_correct: Boolean(opt.is_correct),
                imageName: String(opt.imageName || ''),
                imageServerPreviewUrl: String(opt.imageServerPreviewUrl || ''),
                existing_media_id: opt.existing_media_id ? String(opt.existing_media_id) : '',
                temp_image_id: opt.temp_image_id ? String(opt.temp_image_id) : '',
                remove_image: Boolean(opt.remove_image),
            })),
        }));

        return {
            form: safeForms,
            cover: {
                previewUrl: String(this.coverPreviewUrl || ''),
                mediaId: String(this.coverMediaId || ''),
                existingMediaId: String(this.existingCoverMediaId || ''),
                existingPreviewUrl: String(this.existingCoverPreviewUrl || ''),
                isTemporary: Boolean(this.coverIsTemporary),
                hasExistingCover: Boolean(this.hasExistingCover),
                remove: Boolean(this.removeCover),
            },
            questions: safeQuestions,
            gameKey: safeForms.game_key,
            ...(this.contentSetUuid ? { revision: this.draftRevision } : {}),
            v: GAME_BUILDER_DRAFT_VERSION,
        };
    },
    captureInitialSnapshot() {
        this.initialSnapshot = this.serializeBuilderState();
        this.isSubmitting = false;
    },
    serializeBuilderState() {
        return JSON.stringify(this.buildDraftPayload());
    },
    hasSeedContent() {
        return String(this.form.title || '').trim() !== ''
            || String(this.form.description || '').trim() !== ''
            || this.selectedGradeIds().length > 0
            || this.hasGradeOther()
            || String(this.form.subject_id || '').trim() !== ''
            || this.hasCoverImage()
            || this.questions.some((question) => !this.isQuestionEmpty(question));
    },
    hasPendingChanges() {
        return this.serializeBuilderState() !== this.initialSnapshot;
    },
    normalizeSubjects(subjects) {
        return this.objectValues(subjects)
            .map((subject) => ({
                id: String(subject?.id ?? ''),
                name: String(subject?.name ?? ''),
                grade_id: subject?.grade_id ?? null,
                grade_ids: this.objectValues(subject?.grade_ids).map((gradeId) => String(gradeId)).filter((gradeId) => gradeId !== ''),
                is_fallback: subject?.is_fallback === true || String(subject?.id ?? '') === 'other',
            }))
            .filter((subject) => subject.id !== '' && subject.name !== '');
    },
    normalizeGradeIds(values) {
        return this.objectValues(values)
            .map((gradeId) => String(gradeId ?? '').trim())
            .filter((gradeId) => gradeId !== '')
            .filter((gradeId, index, items) => items.indexOf(gradeId) === index);
    },
    selectedGradeIds() {
        const values = this.normalizeGradeIds(this.form.grade_ids);

        if (values.length > 0) {
            return values;
        }

        return this.form.grade_id ? [String(this.form.grade_id)] : [];
    },
    syncPrimaryGrade() {
        const grades = this.selectedGradeIds();
        this.form.grade_ids = grades;
        this.form.grade_id = grades[0] || '';
    },
    primaryGradeId() {
        return this.selectedGradeIds()[0] || '';
    },
    gradeSelected(gradeId) {
        return this.selectedGradeIds().includes(String(gradeId || ''));
    },
    gradeOtherLabel() {
        return String(this.form.grade_other || '').trim();
    },
    hasGradeOther() {
        return this.gradeOtherLabel() !== '';
    },
    openGradeOther() {
        this.gradeOtherDraft = this.gradeOtherLabel();
        this.gradeOtherOpen = true;
    },
    closeGradeOther() {
        this.gradeOtherOpen = false;
    },
    // One selection at a time (O-366): confirming a free level clears the
    // grades, and picking a grade clears the label, so the pair is never posted.
    confirmGradeOther() {
        const label = String(this.gradeOtherDraft || '').replace(/\s+/g, ' ').trim().slice(0, 40);

        this.markFieldTouched('grade');
        this.form.grade_other = label;

        if (label !== '') {
            this.form.grade_ids = [];
            this.form.grade_id = '';
            this.syncPrimaryGrade();
        }

        this.gradeOtherOpen = false;
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.persistDraft();
    },
    clearGradeOther() {
        this.form.grade_other = '';
        this.gradeOtherDraft = '';
        this.gradeOtherOpen = false;
        this.persistDraft();
    },
    toggleGrade(gradeId) {
        const nextGradeId = String(gradeId || '').trim();
        if (nextGradeId === '') {
            return;
        }

        this.markFieldTouched('grade');
        this.form.grade_other = '';

        const selected = new Set(this.selectedGradeIds());
        if (selected.has(nextGradeId)) {
            selected.delete(nextGradeId);
        } else {
            selected.add(nextGradeId);
        }

        this.form.grade_ids = Array.from(selected);
        this.syncPrimaryGrade();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.persistDraft();
    },
    availableSubjects() {
        if (this.selectedGradeIds().length === 0 && !this.hasGradeOther()) {
            return [];
        }

        const subjects = this.realAvailableSubjects();
        const preservedSubject = this.preservedSubjectOption();
        const fallback = this.fallbackSubjectOption();

        if (preservedSubject && !subjects.some((subject) => subject.id === preservedSubject.id)) {
            subjects.push(preservedSubject);
        }

        if (fallback) {
            return subjects.some((subject) => subject.id === fallback.id)
                ? subjects
                : [...subjects, fallback];
        }

        return subjects;
    },
    realAvailableSubjects() {
        if (this.selectedGradeIds().length === 0) {
            // A free level has no grade->subject association, so every subject is
            // offered rather than none (O-366); without this the set cannot be
            // saved at all, because the subject itself is required.
            return this.hasGradeOther()
                ? this.subjects.filter((subject) => !subject.is_fallback)
                : [];
        }

        return this.subjects
            .filter((subject) => !subject.is_fallback)
            .filter((subject) => this.subjectMatchesGrade(subject));
    },
    fallbackSubjectOption() {
        return this.subjects.find((subject) => subject.is_fallback) || null;
    },
    preservedSubjectOption() {
        const subjectId = String(this.form.subject_id || '');

        if (
            subjectId === ''
            || subjectId === 'other'
            || subjectId !== String(this.initialSubjectId || '')
            || this.selectedGradeIds().join(',') !== this.initialGradeIds.join(',')
        ) {
            return null;
        }

        return this.subjects.find((subject) => subject.id === subjectId) || null;
    },
    subjectMatchesGrade(subject) {
        const selectedGradeIds = this.selectedGradeIds();
        if (selectedGradeIds.length === 0) {
            return false;
        }

        const gradeIds = this.objectValues(subject?.grade_ids).map((value) => String(value)).filter((value) => value !== '');
        if (gradeIds.length > 0) {
            return selectedGradeIds.some((gradeId) => gradeIds.includes(gradeId));
        }

        if (subject?.grade_id === null || subject?.grade_id === undefined || subject?.grade_id === '') {
            return false;
        }

        return selectedGradeIds.includes(String(subject.grade_id));
    },
    syncSubjectSelection() {
        this.syncPrimaryGrade();

        if (this.selectedGradeIds().length === 0 && !this.hasGradeOther()) {
            this.form.subject_id = '';
            return;
        }

        const fallback = this.fallbackSubjectOption();
        const availableSubjects = this.availableSubjects();
        const subjectId = String(this.form.subject_id || '');

        if (!subjectId && fallback && availableSubjects.length === 1 && availableSubjects[0].id === fallback.id) {
            this.form.subject_id = fallback.id;
            return;
        }

        if (!subjectId) {
            return;
        }

        const stillAvailable = availableSubjects.some((subject) => subject.id === subjectId);
        if (!stillAvailable) {
            this.form.subject_id = fallback && availableSubjects.length === 1 && availableSubjects[0].id === fallback.id
                ? fallback.id
                : '';
        }

        this.syncSubjectSelectElement();
    },
    selectGrade(gradeId) {
        this.form.grade_ids = String(gradeId || '') ? [String(gradeId || '')] : [];
        this.syncPrimaryGrade();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.persistDraft();
    },
    // True/false is pinned to yes/no and odd-one-out to test; every other game key
    // keeps the shared builder's type tabs.
    booleanOnly() {
        return String(this.form.game_key || '') === 'true_false';
    },
    testOnly() {
        return String(this.form.game_key || '') === 'odd_one_out';
    },
    builderType(type) {
        if (this.booleanOnly()) {
            return 'yes_no';
        }

        return this.testOnly() ? 'test' : normalizeBuilderType(type);
    },
    legacyTestQuestions() {
        if (!this.booleanOnly()) {
            return [];
        }

        return this.questions.filter((question) => normalizeBuilderType(question?.type) === 'test');
    },
    // Legacy test items are never silently deleted or auto-converted: the teacher
    // converts or removes each one, and the answer stays unset until they pick it.
    convertLegacyTestQuestion(question) {
        if (!question) {
            return;
        }

        question.type = 'yes_no';
        question.options = this.defaultOptions();
        question.correct_option = null;
        question.correct_bool = null;
        this.persistDraft();
    },
    setActiveType(type) {
        this.questions = this.questions.filter((question) => !this.isQuestionEmpty(question));
        this.activeType = this.builderType(type);
        this.ensureActiveTypeQuestion();
        this.persistDraft();
    },
    atQuestionLimit() {
        return this.questions.length >= this.max;
    },
    questionLimitMessage() {
        return this.labels.limitReached || this.labels.maxReached || '';
    },
    addQuestion(type = this.activeType) {
        // Live guard: the plan ceiling comes from the server (`limits.max`), so the
        // builder blocks the extra question before it can ever reach validation.
        if (this.atQuestionLimit()) {
            this.notify(this.questionLimitMessage(), 'warning');
            return;
        }

        this.questions.push(this.questionTemplate(normalizeBuilderType(type)));
        this.persistDraft();

        if (this.atQuestionLimit()) {
            this.$nextTick(() => this.$refs.questionLimitHint?.focus({ preventScroll: true }));
        }
    },
    prepareForSubmit(event = null) {
        event?.preventDefault?.();

        if (this.isSaving()) {
            return false;
        }

        this.submissionAttempted = true;
        this.syncSubjectSelection();

        const errors = this.collectErrors();
        if (errors.length > 0) {
            void this.revealError(errors[0]);
            return false;
        }

        this.isSubmitting = true;
        void this.postForm(event?.target || null);

        return false;
    },
    async postForm(form) {
        if (this.serverDraftWrites.size > 0) {
            this.submitHeldForServerDraft = true;
            await waitForPendingWrites(this.serverDraftWrites, DRAFT_WRITE_SUBMIT_WAIT_MS, window);
        }

        const errors = this.collectErrors();
        if (errors.length > 0) {
            this.isSubmitting = false;
            this.submitHeldForServerDraft = false;
            void this.revealError(errors[0]);
            return false;
        }

        this.questions = this.questions.filter((question) => !this.isQuestionEmpty(question));
        await this.nextRender();

        if (!form) {
            return false;
        }

        window.HTMLFormElement.prototype.submit.call(form);

        return true;
    },
    nextRender() {
        return new Promise((resolve) => this.$nextTick(resolve));
    },
    guardImplicitSubmit(event) {
        preventImplicitSubmit(event);
    },
    revealError(entry) {
        this.revealedKey = entry?.key || '';

        return revealBuilderError(entry, {
            notify: (message) => notifyBuilderError(message, window),
            tick: () => this.nextRender(),
            win: window,
        });
    },
    builderNode(selector) {
        return this.$root?.querySelector?.(selector) || null;
    },
    builderField(name) {
        return this.builderNode(`[data-builder-field="${name}"]`);
    },
    builderItem(questionId) {
        const nodes = this.$root?.querySelectorAll?.('[data-builder-item]') || [];

        return Array.from(nodes).find((node) => node.dataset?.builderItem === String(questionId)) || null;
    },
    isMarked(key) {
        return this.revealedKey !== '' && this.revealedKey === key && this.collectErrors().some((entry) => entry.key === key);
    },
    isQuestionMarked(question) {
        return this.revealedKey.startsWith(`question.${question?.id}.`) && this.isMarked(this.revealedKey);
    },
    questionErrorKey(question, field) {
        return `question.${question?.id}.${field}`;
    },
    lengthLimitError(value, limit, label) {
        return String(value || '').length > limit ? String(label || '').replace(':max', String(limit)) : '';
    },
    titleMaxError() {
        return this.lengthLimitError(this.form.title, 150, this.labels.titleMax);
    },
    descriptionMaxError() {
        return this.lengthLimitError(this.form.description, 300, this.labels.descriptionMax);
    },
    promptMaxError(question) {
        return this.lengthLimitError(question?.prompt, 1000, this.labels.promptMax);
    },
    questionPromptError(question) {
        return this.promptError(question) || this.promptMaxError(question);
    },
    questionOptionsError(question) {
        return this.testOptionsError(question)
            || (this.optionMaxIndex(question) >= 0 ? String(this.labels.optionMax || '').replace(':max', '500') : '');
    },
    optionMaxIndex(question) {
        if (normalizeBuilderType(question?.type) !== 'test') {
            return -1;
        }

        return this.ensureOptionSlots(question?.options).findIndex((option) => String(option?.text || '').length > 500);
    },
    subjectGradeError() {
        const subjectId = String(this.form.subject_id || '');

        if (subjectId === '' || subjectId === 'other' || this.selectedGradeIds().length === 0) {
            return '';
        }

        return this.availableSubjects().some((subject) => subject.id === subjectId)
            ? ''
            : (this.labels.subjectGrade || this.labels.subjectRequired || '');
    },
    fieldTarget(key, rank, focus = null) {
        return {
            key,
            order: [rank, -1, 0],
            scrollTo: 'anchor',
            resolveAnchor: () => this.builderField(key),
            resolveFocus: () => (focus ? this.builderNode(focus) : null),
        };
    },
    questionTarget(question, index, control) {
        const focus = {
            prompt: '[data-builder-prompt]',
            image: '[data-builder-image]',
            correct: normalizeBuilderType(question?.type) === 'yes_no' ? '[data-builder-correct-bool]' : '[data-builder-correct]',
        }[control];
        const optionMaxIndex = this.optionMaxIndex(question);
        const emptyOption = this.ensureOptionSlots(question?.options).findIndex((option, optionIndex) => (this.testOnly() || optionIndex < 2) && String(option?.text || '').trim() === '' && !(this.testOnly() && this.optionHasImage(option)));
        const optionFocus = `[data-builder-option="${optionMaxIndex >= 0 ? optionMaxIndex : Math.max(0, emptyOption)}"]`;

        return {
            key: this.questionErrorKey(question, control),
            order: [20, index, { prompt: 0, image: 1, options: 2, correct: 3 }[control] ?? 4],
            reveal: () => {
                const type = this.builderType(question.type);

                if (this.activeType !== type) {
                    this.activeType = type;
                }
            },
            resolveAnchor: () => this.builderItem(question.id),
            resolveFocus: () => this.builderItem(question.id)?.querySelector?.(focus || optionFocus) || null,
        };
    },
    collectErrors() {
        const entries = [];
        const add = (target, message) => {
            if (message) {
                entries.push({ ...target, message });
            }
        };

        add(this.fieldTarget('title', 0, '#title'), this.titleError() || this.titleMaxError());
        add(this.fieldTarget('description', 1, '#description'), this.descriptionError() || this.descriptionMaxError());
        add(this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), this.gradeError());
        add(this.fieldTarget('cover', 3), this.coverUploading ? (this.labels.imageUploading || 'Uploading...') : '');
        add(this.fieldTarget('language', 4, '[data-builder-field="language"] button'), this.languageError());
        add(this.fieldTarget('subject', 5, '#subject_id'), this.subjectError() || this.subjectGradeError());

        const questions = this.effectiveQuestions();
        if (questions.length < this.min) {
            add(this.fieldTarget('questions', 10), this.labels.questionsMin || '');
        } else if (questions.length > this.max) {
            add(this.fieldTarget('questions', 10), this.questionLimitMessage());
        }

        const legacy = this.legacyTestQuestions();
        add(this.fieldTarget('legacy', 11), legacy.length > 0 ? (this.labels.legacyTestTitle || '') : '');

        this.questions.forEach((question, index) => {
            if (this.isQuestionEmpty(question) || legacy.includes(question)) {
                return;
            }

            add(this.questionTarget(question, index, 'prompt'), this.questionPromptError(question));
            add(this.questionTarget(question, index, 'image'), question.imageUploading ? (this.labels.imageUploading || 'Uploading...') : '');
            add(this.questionTarget(question, index, 'options'), this.questionOptionsError(question));
            add(this.questionTarget(question, index, 'correct'), this.correctOptionError(question) || this.correctBoolError(question));
        });

        return mergeServerErrors(sortBuilderErrors(entries), this.serverErrors);
    },
    serverErrorTarget(key) {
        const meta = {
            title: ['title', 0, '#title', () => this.form.title],
            description: ['description', 1, '#description', () => this.form.description],
            language: ['language', 4, '[data-builder-field="language"] button', () => this.form.language],
            subject_id: ['subject', 5, '#subject_id', () => [this.form.subject_id, this.selectedGradeIds()]],
            visibility: ['visibility', 6, '[data-builder-field="visibility"] button', () => this.form.visibility],
            questions: ['questions', 10, null, () => this.effectiveQuestions().length],
        }[key];

        if (meta) {
            return { ...this.fieldTarget(meta[0], meta[1], meta[2]), snapshot: meta[3] };
        }

        if (key === 'grade_id' || key === 'grade_ids' || /^grade_ids\.\d+$/.test(key)) {
            return { ...this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), snapshot: () => this.selectedGradeIds() };
        }

        if (/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/.test(key)) {
            return { ...this.fieldTarget('cover', 3), snapshot: () => [this.coverMediaId, this.existingCoverMediaId, this.removeCover, this.coverPreviewUrl] };
        }

        const match = key.match(/^questions\.(\d+)\.([a-z_]+)/);
        const question = match ? this.questions[Number(match[1])] : null;

        if (!question) {
            return null;
        }

        const field = match[2];
        const control = ['prompt', 'type'].includes(field)
            ? 'prompt'
            : (field === 'options' ? 'options' : (['correct_option', 'correct_bool'].includes(field) ? 'correct' : 'image'));

        return {
            ...this.questionTarget(question, Number(match[1]), control),
            snapshot: () => [question.type, question.prompt, question.options, question.correct_option, question.correct_bool, question.temp_image_id, question.existing_media_id, question.remove_image],
        };
    },
    initServerErrors() {
        if (config.serverErrors?.revision) {
            this.$nextTick(() => {
                void this.revealError({ resolveAnchor: () => this.builderNode('[data-builder-summary]') });
            });

            return;
        }

        const { entries, unmapped } = serverErrorEntries(config.serverErrors, (key) => this.serverErrorTarget(key));

        this.serverErrors = entries;

        if (entries.length === 0 && unmapped === 0) {
            return;
        }

        this.submissionAttempted = true;
        const [first] = this.collectErrors();

        if (!first) {
            return;
        }

        this.$nextTick(() => {
            void this.revealError(first);
        });
    },
    clearCoverImage() {
        const tempMediaId = this.coverIsTemporary ? String(this.coverMediaId || '') : '';
        revokeObjectUrl(this.coverPreviewUrl);

        if (tempMediaId !== '') {
            void this.deleteTemporaryMedia(tempMediaId);
        }

        if (this.coverIsTemporary && this.hasExistingCover && this.existingCoverMediaId) {
            this.coverPreviewUrl = this.existingCoverPreviewUrl;
            this.coverMediaId = '';
            this.coverIsTemporary = false;
            this.coverUploading = false;
            this.coverError = '';
            this.removeCover = false;
            this.persistDraft();
            return;
        }

        this.coverPreviewUrl = '';
        this.removeCover = this.hasExistingCover && !this.coverIsTemporary;
        this.coverMediaId = '';
        this.coverIsTemporary = false;
        this.coverUploading = false;
        this.coverError = '';

        const input = document.getElementById('cover_image');
        if (input) {
            input.value = '';
        }

        this.persistDraft();
    },
    coverStatusLabel() {
        if (this.coverUploading) {
            return this.labels.imageUploading || 'Uploading...';
        }

        return this.labels.coverSelected || 'Cover selected';
    },
    hasCoverImage() {
        return !this.removeCover && Boolean(this.coverPreviewUrl || this.coverMediaId || this.hasExistingCover);
    },
    removeQuestion(index) {
        if (this.questions.length <= this.removeFloor) {
            return;
        }

        this.clearQuestionImage(this.questions[index], { persist: false });
        this.questions.splice(index, 1);
        this.ensureActiveTypeQuestion();
        this.persistDraft();
    },
    ensureMinimumQuestions() {
        while (this.questions.length < this.openSlots) {
            this.questions.push(this.questionTemplate(this.activeType));
        }
    },
    ensureActiveTypeQuestion() {
        if (!this.hasQuestionsForType(this.activeType) && this.questions.length < this.max) {
            this.questions.push(this.questionTemplate(this.activeType));
        }
    },
    questionTemplate(type = 'test') {
        const normalizedType = this.builderType(type);

        return {
            id: builderUuid(),
            persistedId: '',
            type: normalizedType,
            prompt: '',
            correct_option: null,
            correct_bool: null,
            imageName: '',
            imagePreviewUrl: '',
            imageServerPreviewUrl: '',
            imageLocalPreviewUrl: '',
            existing_media_id: '',
            existingImageName: '',
            existingImagePreviewUrl: '',
            temp_image_id: '',
            remove_image: false,
            imageUploading: false,
            imageError: '',
            touchedFields: {},
            options: this.defaultOptions(),
        };
    },
    emptyOption() {
        return {
            text: '',
            is_correct: false,
            imageName: '',
            imagePreviewUrl: '',
            imageServerPreviewUrl: '',
            imageLocalPreviewUrl: '',
            existing_media_id: '',
            existingImageName: '',
            existingImagePreviewUrl: '',
            temp_image_id: '',
            remove_image: false,
            imageUploading: false,
            imageProcessing: false,
            imageError: '',
        };
    },
    defaultOptions() {
        return this.letters.slice(0, 4).map(() => this.emptyOption());
    },
    normalizeOption(option) {
        const src = option && typeof option === 'object' ? option : {};
        const tempMediaId = mediaReference(src.temp_image_uuid, src.temp_image_id);
        const currentImageIsSaved = tempMediaId === '';
        const existingImageName = String(
            src.existingImageName
            || src.existing_image_name
            || (currentImageIsSaved ? (src.imageName || src.image_name) : '')
            || '',
        );
        const existingImagePreviewUrl = String(
            src.existingImagePreviewUrl
            || src.existing_image_preview_url
            || (currentImageIsSaved
                ? (src.imageServerPreviewUrl || src.image_server_preview_url || src.imagePreviewUrl || src.image_preview_url)
                : '')
            || '',
        );
        const removeImage = src.remove_image === true || src.remove_image === '1' || src.remove_image === 1;

        return {
            ...this.emptyOption(),
            text: String(src.text || ''),
            is_correct: src.is_correct === true || src.is_correct === '1' || src.is_correct === 1,
            imageName: removeImage ? '' : String(src.imageName || src.image_name || existingImageName || ''),
            imagePreviewUrl: removeImage
                ? ''
                : String(src.imagePreviewUrl || src.image_preview_url || src.imageServerPreviewUrl || existingImagePreviewUrl || ''),
            imageServerPreviewUrl: removeImage
                ? ''
                : String(src.imageServerPreviewUrl || src.image_server_preview_url || src.imagePreviewUrl || src.image_preview_url || existingImagePreviewUrl || ''),
            existing_media_id: mediaReference(src.existing_media_uuid, src.existing_media_id),
            existingImageName,
            existingImagePreviewUrl,
            temp_image_id: tempMediaId,
            remove_image: removeImage,
            imageError: String(src.imageError || ''),
        };
    },
    ensureOptionSlots(options) {
        const normalized = this.objectValues(options).map((option) => this.normalizeOption(option));

        while (normalized.length < 4) {
            normalized.push(this.emptyOption());
        }

        return normalized.slice(0, 4);
    },
    optionHasImage(option) {
        if (option?.temp_image_id) {
            return true;
        }

        if (option?.remove_image) {
            return false;
        }

        return Boolean(
            option?.imagePreviewUrl
            || option?.imageName
            || option?.existingImagePreviewUrl
            || option?.existingImageName
            || option?.existing_media_id,
        );
    },
    optionHasContent(option) {
        return String(option?.text || '').trim() !== '' || (this.testOnly() && this.optionHasImage(option));
    },
    isQuestionEmpty(question) {
        const prompt = String(question?.prompt || '').trim();
        const hasImage = this.questionHasImage(question);
        const hasOptionText = this.ensureOptionSlots(question?.options).some((option) => this.optionHasContent(option));

        return prompt === '' && !hasImage && !hasOptionText;
    },
    normalizeQuestion(question) {
        const src = question && typeof question === 'object' ? question : {};
        const options = this.ensureOptionSlots(src.options);
        const normalizedType = normalizeBuilderType(src.type);
        const fallbackCorrectOption = options.findIndex((option) => option.is_correct);
        const hasExplicitCorrectOption = src.correct_option !== ''
            && src.correct_option !== null
            && src.correct_option !== undefined
            && Number.isFinite(Number(src.correct_option));
        const tempMediaId = mediaReference(src.temp_image_uuid, src.temp_image_id);
        const currentImageIsSaved = tempMediaId === '';
        const existingImageName = String(
            src.existingImageName
            || src.existing_image_name
            || (currentImageIsSaved ? (src.imageName || src.image_name) : '')
            || '',
        );
        const existingImagePreviewUrl = String(
            src.existingImagePreviewUrl
            || src.existing_image_preview_url
            || (currentImageIsSaved
                ? (src.imageServerPreviewUrl || src.image_server_preview_url || src.imagePreviewUrl || src.image_preview_url)
                : '')
            || '',
        );
        const removeImage = src.remove_image === true || src.remove_image === '1' || src.remove_image === 1;
        const currentImagePreviewUrl = removeImage
            ? ''
            : String(src.imagePreviewUrl || src.image_preview_url || existingImagePreviewUrl || '');
        const currentImageServerPreviewUrl = removeImage
            ? ''
            : String(src.imageServerPreviewUrl || src.image_server_preview_url || src.imagePreviewUrl || src.image_preview_url || existingImagePreviewUrl || '');
        const currentImageName = removeImage
            ? ''
            : String(src.imageName || src.image_name || existingImageName || '');

        return {
            id: String(src.id || builderUuid()),
            persistedId: src.persistedId
                ? String(src.persistedId)
                : (src.persisted_id ? String(src.persisted_id) : ''),
            type: normalizedType,
            prompt: String(src.prompt || ''),
            correct_option: hasExplicitCorrectOption
                ? Number(src.correct_option)
                : (fallbackCorrectOption >= 0 ? fallbackCorrectOption : null),
            correct_bool: this.isBooleanSelection(src.correct_bool)
                ? (src.correct_bool === true || src.correct_bool === '1' || src.correct_bool === 1)
                : null,
            imageName: currentImageName,
            imagePreviewUrl: currentImagePreviewUrl,
            imageServerPreviewUrl: currentImageServerPreviewUrl,
            imageLocalPreviewUrl: '',
            existing_media_id: mediaReference(src.existing_media_uuid, src.existing_media_id),
            existingImageName,
            existingImagePreviewUrl,
            temp_image_id: tempMediaId,
            remove_image: removeImage,
            imageUploading: false,
            imageError: String(src.imageError || ''),
            touchedFields: src.touchedFields && typeof src.touchedFields === 'object' ? { ...src.touchedFields } : {},
            options,
        };
    },
    objectValues(value) {
        if (Array.isArray(value)) {
            return value;
        }

        if (value && typeof value === 'object') {
            return Object.values(value);
        }

        return [];
    },
    questionField(index, field) {
        return `questions[${index}][${field}]`;
    },
    csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content || '';
    },
    uploadHeaders() {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };

        const token = this.csrfToken();
        if (token) {
            headers['X-CSRF-TOKEN'] = token;
        }

        return headers;
    },
    tempMediaDeleteUrl(mediaId) {
        return temporaryMediaDeleteUrl(this.tempMediaDeleteUrlTemplate, mediaId);
    },
    deleteTemporaryMedia(mediaId) {
        return destroyTemporaryMedia(this.tempMediaDeleteUrlTemplate, mediaId, this.uploadHeaders());
    },
    releaseQuestionMedia(question) {
        return releaseSharedQuestionMedia(this.questions, question, (mediaId) => this.deleteTemporaryMedia(mediaId));
    },
    imageReuseKey(question) {
        return String(question?.id || '');
    },
    imageReuseCandidates(source) {
        const type = normalizeBuilderType(source?.type);

        return this.questions.filter((question) => question !== source && normalizeBuilderType(question?.type) === type);
    },
    imageReuseUploadReady() {
        return this.uploadUrl !== '';
    },
    imageReuseSourceReady() {
        return true;
    },
    imageReuseRowTitle(row) {
        return this.questionTitle(row, this.questions.indexOf(row));
    },
    imageReusePromptText(row) {
        return row?.prompt;
    },
    afterImageReuseTarget() {},
    afterImageReuse() {
        this.persistDraft();
    },
    purgeCurrentTemporaryMedia() {
        const mediaIds = new Set();
        const savedMediaIds = new Set(this.questions
            .map((question) => String(question?.existing_media_id || ''))
            .filter((mediaId) => mediaId !== ''));
        const previewUrls = new Set();

        if (this.coverIsTemporary && this.coverMediaId) {
            mediaIds.add(String(this.coverMediaId));
        }

        this.questions.forEach((question) => {
            if (question?.temp_image_id && !savedMediaIds.has(String(question.temp_image_id))) {
                mediaIds.add(String(question.temp_image_id));
            }

            if (question?.imageLocalPreviewUrl) {
                previewUrls.add(String(question.imageLocalPreviewUrl));
            }
        });

        previewUrls.forEach((url) => revokeObjectUrl(url));

        mediaIds.forEach((mediaId) => {
            void this.deleteTemporaryMedia(mediaId);
        });
    },
    firstErrorMessage(payload) {
        if (!payload || typeof payload !== 'object') {
            return '';
        }

        if (typeof window.edugamesFirstPayloadError === 'function') {
            return window.edugamesFirstPayloadError(payload) || '';
        }

        if (typeof payload.message === 'string' && payload.message.trim() !== '') {
            return payload.message.trim();
        }

        const errors = Object.values(payload.errors || {}).flat();
        const first = errors[0];

        if (typeof first === 'string') {
            return first;
        }

        return first && typeof first === 'object' && typeof first.message === 'string' ? first.message : '';
    },
    validateRequiredMetadata() {
        return this.descriptionError() || this.languageError() || this.gradeError() || this.subjectError();
    },
    markFieldTouched(field) {
        const key = String(field || '').trim();

        if (key !== '' && Object.prototype.hasOwnProperty.call(this.touchedFields, key)) {
            this.touchedFields[key] = true;
        }
    },
    markQuestionTouched(question, field) {
        if (!question || typeof question !== 'object') {
            return;
        }

        const key = String(field || '').trim();
        if (key === '') {
            return;
        }

        question.touchedFields = {
            ...(question.touchedFields && typeof question.touchedFields === 'object' ? question.touchedFields : {}),
            [key]: true,
        };
    },
    shouldShowFieldError(field) {
        return this.submissionAttempted || this.touchedFields[String(field || '').trim()] === true;
    },
    shouldShowQuestionError(question, field) {
        if (this.submissionAttempted) {
            return true;
        }

        const touched = question?.touchedFields && typeof question.touchedFields === 'object'
            ? question.touchedFields
            : {};
        const key = String(field || '').trim();

        return touched[key] === true;
    },
    syncSubjectSelectElement() {
        this.$nextTick(() => {
            const select = this.$refs.subjectSelect;
            const value = String(this.form.subject_id || '');

            if (!select) {
                return;
            }

            select.value = value;

            if (select._x_model?.set) {
                select._x_model.set(value);
            }
        });
    },
    isBooleanSelection(value) {
        return [true, false, 1, 0, '1', '0'].includes(value);
    },
    titleError() {
        const value = String(this.form.title || '').trim();

        if (value === '') {
            return this.labels.titleRequired || '';
        }

        if (value.length < 3) {
            return this.labels.titleMin || '';
        }

        return '';
    },
    descriptionError() {
        const value = String(this.form.description || '').trim();

        if (value === '') {
            return this.labels.descriptionRequired || '';
        }

        if (value.length < 20) {
            return String(this.labels.descriptionMin || '').replace(':min', '20');
        }

        return '';
    },
    languageError() {
        return String(this.form.language || '').trim() === ''
            ? (this.labels.languageRequired || '')
            : '';
    },
    gradeError() {
        if (this.hasGradeOther()) {
            return '';
        }

        return this.selectedGradeIds().length === 0
            ? (this.labels.gradeRequired || '')
            : '';
    },
    subjectError() {
        return String(this.form.subject_id || '').trim() === ''
            ? (this.labels.subjectRequired || '')
            : '';
    },
    effectiveQuestions() {
        return this.questions.filter((question) => !this.isQuestionEmpty(question));
    },
    hasPendingUploads() {
        return this.coverUploading
            || this.questions.some((question) => question.imageUploading
                || (Array.isArray(question.options) && question.options.some((option) => option?.imageUploading)));
    },
    questionHasOptionContent(question) {
        return this.ensureOptionSlots(question?.options).some((option) => this.optionHasContent(option));
    },
    promptError(question) {
        const needsPrompt = this.questionHasOptionContent(question)
            || this.questionHasImage(question)
            || this.isBooleanSelection(question?.correct_bool)
            || Number.isInteger(question?.correct_option)
            || this.effectiveQuestions().length === 0;

        if (this.promptReady(question) || !needsPrompt) {
            return '';
        }

        return this.labels.promptRequired || '';
    },
    testOptionsError(question) {
        if (normalizeBuilderType(question?.type) !== 'test') {
            return '';
        }

        if (!this.promptReady(question) && !this.questionHasOptionContent(question)) {
            return '';
        }

        const filledOptions = this.ensureOptionSlots(question?.options)
            .filter((option) => this.optionHasContent(option));

        if (this.testOnly()) {
            return filledOptions.length >= 4
                ? ''
                : (this.labels.testOptionsFourRequired || '');
        }

        return filledOptions.length >= 2
            ? ''
            : (this.labels.testOptionsRequired || '');
    },
    correctOptionError(question) {
        if (normalizeBuilderType(question?.type) !== 'test') {
            return '';
        }

        if (!this.promptReady(question) && !this.questionHasOptionContent(question)) {
            return '';
        }

        const idx = question?.correct_option;
        const correctFilled = Number.isInteger(idx) && idx >= 0
            && this.optionHasContent(this.ensureOptionSlots(question?.options)[idx]);

        return correctFilled ? '' : (this.labels.correctOptionRequired || '');
    },
    correctBoolError(question) {
        if (normalizeBuilderType(question?.type) !== 'yes_no' || !this.promptReady(question)) {
            return '';
        }

        return this.isBooleanSelection(question?.correct_bool)
            ? ''
            : (this.labels.correctBoolRequired || '');
    },
    questionIsValid(question) {
        if (this.promptError(question) !== '') {
            return false;
        }

        if (normalizeBuilderType(question?.type) === 'test') {
            return this.testOptionsError(question) === '' && this.correctOptionError(question) === '';
        }

        return this.correctBoolError(question) === '';
    },
    isSaving() {
        return this.isSubmitting || this.submitHeldForServerDraft;
    },
    canSubmit() {
        const questions = this.effectiveQuestions();

        return !this.isSaving()
            && !this.hasPendingUploads()
            && this.titleError() === ''
            && this.validateRequiredMetadata() === ''
            && questions.length >= this.min
            && questions.length <= this.max
            && questions.every((question) => this.questionIsValid(question));
    },
    firstBlockingError() {
        const metadataError = this.titleError() || this.validateRequiredMetadata();

        if (metadataError) {
            return metadataError;
        }

        if (this.hasPendingUploads()) {
            return this.labels.imageUploading || 'Uploading...';
        }

        const questions = this.effectiveQuestions();
        if (questions.length < this.min) {
            return this.labels.questionsMin || '';
        }

        if (this.legacyTestQuestions().length > 0) {
            return this.labels.legacyTestTitle || '';
        }

        const invalidQuestion = questions.find((question) => !this.questionIsValid(question));

        if (!invalidQuestion) {
            return '';
        }

        return this.promptError(invalidQuestion)
            || this.testOptionsError(invalidQuestion)
            || this.correctOptionError(invalidQuestion)
            || this.correctBoolError(invalidQuestion);
    },
    notify(message, type = 'warning') {
        if (typeof message !== 'string' || message.trim() === '') {
            return;
        }

        window.dispatchEvent(new CustomEvent('toast', {
            detail: {
                type,
                message: message.trim(),
            },
        }));
    },
    optionField(questionIndex, optionIndex, field) {
        return `questions[${questionIndex}][options][${optionIndex}][${field}]`;
    },
    optionPlaceholder(index, optional = false) {
        const letter = this.letters[index] || String(index + 1);
        const template = optional
            ? (this.labels.optionOptionalPlaceholder || 'Option :letter optional')
            : (this.labels.optionPlaceholder || 'Option :letter');

        return template.replace(':letter', letter);
    },
    questionTitle(question, index) {
        const typeLabel = {
            test: this.labels.testQuestion || 'Test question',
            yes_no: this.labels.yesNoQuestion || 'True / False',
        }[normalizeBuilderType(question?.type)] || 'Question';

        return `${this.questionTypeIndex(index)}. ${typeLabel}`;
    },
    questionTypeIndex(index) {
        const type = normalizeBuilderType(this.questions[index]?.type);
        let position = 0;

        this.questions.forEach((question, currentIndex) => {
            if (currentIndex <= index && normalizeBuilderType(question?.type) === type) {
                position += 1;
            }
        });

        return position || 1;
    },
    hasQuestionsForType(type = this.activeType) {
        const normalizedType = normalizeBuilderType(type);

        return this.questions.some((question) => normalizeBuilderType(question?.type) === normalizedType);
    },
    activeQuestionsCount() {
        return this.questions.filter((question) => normalizeBuilderType(question?.type) === this.activeType).length;
    },
    activeQuestionsCountLabel() {
        const count = this.activeQuestionsCount();
        const template = count === 1
            ? (this.labels.count || ':count question')
            : (this.labels.countPlural || ':count questions');

        return template.replace(':count', String(count));
    },
    async uploadQuestionImage(question, event) {
        const file = event?.target?.files?.[0] || null;
        if (!file) {
            return;
        }

        this.markQuestionTouched(question, 'image');

        const uploadError = imageUploadError(file, this.imageMaxKb, this.labels);
        if (uploadError) {
            question.imageError = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousImage = {
            tempImageId: String(question.temp_image_id || ''),
            previewUrl: String(question.imageServerPreviewUrl || question.existingImagePreviewUrl || ''),
            serverPreviewUrl: String(question.imageServerPreviewUrl || ''),
            imageName: String(question.imageName || ''),
            removeImage: question.remove_image === true,
        };
        let uploadAccepted = false;

        question.imageUploading = true;
        question.imageError = '';
        question.imageName = '';
        question.remove_image = false;

        const replaceMediaId = mediaHeldByOtherQuestion(this.questions, question, String(question.temp_image_id || ''))
            ? ''
            : String(question.temp_image_id || '');

        releaseQuestionPreviewUrl(this.questions, question);
        const localPreviewUrl = replaceObjectUrl(question, 'imageLocalPreviewUrl', file);
        if (localPreviewUrl !== '') {
            question.imagePreviewUrl = localPreviewUrl;
        }

        if (!this.uploadUrl) {
            this.persistDraft();
            question.imageUploading = false;
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (replaceMediaId !== '') {
            formData.append(mediaFieldName('replace_media', replaceMediaId), replaceMediaId);
        }

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.uploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            });

            if (!response.ok) {
                throw new Error(
                    this.firstErrorMessage(payload)
                    || this.labels.imageUploadFailed
                    || 'Image upload failed.',
                );
            }

            uploadAccepted = true;
            question.temp_image_id = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            question.imageServerPreviewUrl = String(payload?.data?.preview_url || question.imageServerPreviewUrl || '');
            question.imagePreviewUrl = String(question.imageLocalPreviewUrl || question.imagePreviewUrl || question.imageServerPreviewUrl || '');
            question.imageName = String(payload?.data?.original_name || file.name || '');
            question.remove_image = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followQuestionImageState(question, previousImage.removeImage);
            }
        } catch (error) {
            question.imageError = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            this.clearRefusedQuestionImage(question, uploadAccepted ? null : previousImage, previousImage.removeImage);
        } finally {
            question.imageUploading = false;
            this.persistDraft();
        }
    },

    async uploadOptionImage(question, option, event) {
        const file = event?.target?.files?.[0] || null;
        if (!file) {
            return;
        }

        this.markQuestionTouched(question, 'options');

        const uploadError = imageUploadError(file, this.imageMaxKb, this.labels);
        if (uploadError) {
            option.imageError = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousImage = {
            tempImageId: String(option.temp_image_id || ''),
            previewUrl: String(option.imageServerPreviewUrl || option.existingImagePreviewUrl || ''),
            serverPreviewUrl: String(option.imageServerPreviewUrl || ''),
            imageName: String(option.imageName || ''),
            removeImage: option.remove_image === true,
        };
        let uploadAccepted = false;

        option.imageUploading = true;
        option.imageError = '';
        option.imageName = '';
        option.remove_image = false;

        releaseQuestionPreviewUrl(this.questions, option);
        const localPreviewUrl = replaceObjectUrl(option, 'imageLocalPreviewUrl', file);
        if (localPreviewUrl !== '') {
            option.imagePreviewUrl = localPreviewUrl;
        }

        if (!this.uploadUrl) {
            this.persistDraft();
            option.imageUploading = false;
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (previousImage.tempImageId !== '') {
            formData.append(mediaFieldName('replace_media', previousImage.tempImageId), previousImage.tempImageId);
        }

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.uploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            });

            if (!response.ok) {
                throw new Error(
                    this.firstErrorMessage(payload)
                    || this.labels.imageUploadFailed
                    || 'Image upload failed.',
                );
            }

            uploadAccepted = true;
            option.temp_image_id = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            option.imageServerPreviewUrl = String(payload?.data?.preview_url || option.imageServerPreviewUrl || '');
            option.imagePreviewUrl = String(option.imageLocalPreviewUrl || option.imagePreviewUrl || option.imageServerPreviewUrl || '');
            option.imageName = String(payload?.data?.original_name || file.name || '');
            option.remove_image = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followQuestionImageState(option, previousImage.removeImage);
            }
        } catch (error) {
            option.imageError = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            this.clearRefusedQuestionImage(option, uploadAccepted ? null : previousImage, previousImage.removeImage);
        } finally {
            option.imageUploading = false;
            this.persistDraft();
        }
    },

    clearRefusedQuestionImage(question, previous = null, removeImage = false) {
        releaseQuestionPreviewUrl(this.questions, question);
        question.imageLocalPreviewUrl = '';
        question.imageServerPreviewUrl = previous ? previous.serverPreviewUrl : '';
        question.temp_image_id = previous ? previous.tempImageId : '';
        question.imageName = previous ? previous.imageName : '';
        question.remove_image = removeImage === true;
        question.imagePreviewUrl = question.remove_image
            ? ''
            : (previous ? previous.previewUrl : String(question.existingImagePreviewUrl || ''));
    },

    async followQuestionImageState(question, removeImage = false) {
        // The waiting note is its own neutral line, never the red error slot
        question.imageProcessing = true;
        question.imageError = '';

        const result = await watchTemporaryImage(this.mediaStateUrlTemplate, question.temp_image_id, this.uploadHeaders());

        question.imageProcessing = false;

        if (result.state === 'ready') {
            question.imageServerPreviewUrl = result.previewUrl;
            question.imagePreviewUrl = String(question.imageLocalPreviewUrl || result.previewUrl);

            return;
        }

        if (result.state === 'processing') {
            return;
        }

        question.imageError = result.message || this.labels.imageUploadFailed || '';
        this.clearRefusedQuestionImage(question, null, removeImage);
    },
    clearRefusedCover(previous = null, removeCover = false) {
        revokeObjectUrl(this.coverPreviewUrl);
        this.coverMediaId = previous ? previous.coverMediaId : '';
        this.coverIsTemporary = previous ? previous.coverIsTemporary : false;
        this.removeCover = removeCover === true;
        this.coverPreviewUrl = this.removeCover
            ? ''
            : (previous ? previous.coverPreviewUrl : String(this.existingCoverPreviewUrl || ''));
    },

    async followCoverImageState(removeCover = false) {
        this.coverError = '';
        this.coverProcessing = true;

        const result = await watchTemporaryImage(this.mediaStateUrlTemplate, this.coverMediaId, this.uploadHeaders());

        this.coverProcessing = false;

        if (result.state === 'ready') {
            this.coverPreviewUrl = result.previewUrl;

            return;
        }

        if (result.state === 'processing') {
            return;
        }

        this.coverError = result.message || this.labels.imageUploadFailed || '';
        this.clearRefusedCover(null, removeCover);
    },
    async uploadCoverImage(event) {
        const file = event?.target?.files?.[0] || null;
        if (!file) {
            return;
        }

        const uploadError = imageUploadError(file, this.coverMaxKb, this.labels);
        if (uploadError) {
            this.coverError = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousCover = {
            coverMediaId: String(this.coverMediaId || ''),
            coverIsTemporary: Boolean(this.coverIsTemporary),
            coverPreviewUrl: String(this.coverPreviewUrl || ''),
            removeCover: this.removeCover === true,
        };
        let coverAccepted = false;

        this.coverUploading = true;
        this.coverError = '';
        this.removeCover = false;

        if (window.URL?.createObjectURL) {
            this.coverPreviewUrl = window.URL.createObjectURL(file);
        }

        if (!this.coverUploadUrl) {
            this.coverUploading = false;
            this.persistDraft();
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (this.coverIsTemporary && this.coverMediaId) {
            formData.append(mediaFieldName('replace_media', this.coverMediaId), this.coverMediaId);
        }

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.coverUploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            });

            if (!response.ok) {
                throw new Error(
                    this.firstErrorMessage(payload)
                    || this.labels.imageUploadFailed
                    || 'Image upload failed.',
                );
            }

            coverAccepted = true;
            this.coverMediaId = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            revokeObjectUrl(this.coverPreviewUrl);
            this.coverPreviewUrl = String(payload?.data?.preview_url || this.coverPreviewUrl || '');
            this.coverIsTemporary = true;
            this.removeCover = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followCoverImageState(previousCover.removeCover);
            }
        } catch (error) {
            this.coverError = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            this.clearRefusedCover(coverAccepted ? null : previousCover, previousCover.removeCover);
        } finally {
            this.coverUploading = false;
            this.persistDraft();
        }
    },
    clearQuestionImage(question, options = {}) {
        if (!question) {
            return;
        }

        const hasExistingImage = Boolean(question.existing_media_id || question.existingImagePreviewUrl || question.existingImageName);
        const tempMediaId = this.releaseQuestionMedia(question);

        question.imageError = '';
        question.imageUploading = false;

        if (tempMediaId !== '' && hasExistingImage) {
            question.imageName = question.existingImageName || '';
            question.imagePreviewUrl = question.existingImagePreviewUrl || '';
            question.imageServerPreviewUrl = question.existingImagePreviewUrl || '';
            question.remove_image = false;
        } else {
            question.imageName = '';
            question.imagePreviewUrl = '';
            question.imageServerPreviewUrl = '';
            question.remove_image = question.existing_media_id !== '' && tempMediaId === '';
        }

        if (options.persist !== false) {
            this.persistDraft();
        }
    },
    clearOptionImage(question, option) {
        if (!option) {
            return;
        }

        const hasExistingImage = Boolean(option.existing_media_id || option.existingImagePreviewUrl || option.existingImageName);
        const tempMediaId = this.releaseQuestionMedia(option);

        option.imageError = '';
        option.imageUploading = false;

        if (tempMediaId !== '' && hasExistingImage) {
            option.imageName = option.existingImageName || '';
            option.imagePreviewUrl = option.existingImagePreviewUrl || '';
            option.imageServerPreviewUrl = option.existingImagePreviewUrl || '';
            option.remove_image = false;
        } else {
            option.imageName = '';
            option.imagePreviewUrl = '';
            option.imageServerPreviewUrl = '';
            option.remove_image = option.existing_media_id !== '' && tempMediaId === '';
        }

        this.markQuestionTouched(question, 'options');
        this.persistDraft();
    },
    async openPreview(url, name = '') {
        if (!url) {
            return;
        }

        const previewUrl = await resolveCachedImagePreviewUrl(url);

        this.previewModal = {
            open: true,
            url: previewUrl || url,
            name: String(name || ''),
        };
    },
    closePreview() {
        this.previewModal = {
            open: false,
            url: '',
            name: '',
        };
    },
    imageStatusLabel(question) {
        if (question.imageUploading) {
            return this.labels.imageUploading || 'Uploading...';
        }

        return this.labels.imageSelected || 'Image selected';
    },
    questionHasImage(question) {
        if (question?.temp_image_id) {
            return true;
        }

        if (question?.remove_image) {
            return false;
        }

        return Boolean(
            question?.imagePreviewUrl
            || question?.imageName
            || question?.existingImagePreviewUrl
            || question?.existingImageName
            || question?.existing_media_id,
        );
    },
    imagePreviewAlt(question, index) {
        return question.prompt || this.questionTitle(question, index);
    },
    coverMediaValue() {
        return this.coverIsTemporary && !this.removeCover ? this.coverMediaId : '';
    },
    coverMediaField() {
        return mediaFieldName('cover_media', this.coverMediaValue());
    },
    existingCoverMediaValue() {
        return !this.coverIsTemporary && !this.removeCover && this.hasExistingCover ? this.existingCoverMediaId : '';
    },
    existingCoverMediaField() {
        return mediaFieldName('existing_cover_media', this.existingCoverMediaValue());
    },
    promptReady(question) {
        return String(question?.prompt || '').trim() !== '';
    },
    optionSelectable(question, optionIndex) {
        return this.promptReady(question)
            && this.optionHasContent(question?.options?.[optionIndex]);
    },
    setCorrectOption(question, optionIndex) {
        if (!this.optionSelectable(question, optionIndex)) {
            return;
        }

        this.markQuestionTouched(question, 'correct_option');
        question.correct_option = optionIndex;

        if (!this.isSaving()) {
            this.persistDraft();
        }
    },
    setCorrectBool(question, value) {
        if (!this.promptReady(question)) {
            return;
        }

        this.markQuestionTouched(question, 'correct_bool');
        question.correct_bool = Boolean(value);

        if (!this.isSaving()) {
            this.persistDraft();
        }
    },
    optionCardClass(question, optionIndex) {
        const selected = Number.isInteger(question?.correct_option) && question.correct_option === optionIndex;
        const ready = this.optionSelectable(question, optionIndex);

        if (selected && ready) {
            return 'border-success-400 bg-success-50 text-success-800 ring-3 ring-success-500/10 dark:border-success-500/40 dark:bg-success-500/10 dark:text-success-200';
        }

        if (!ready) {
            return 'border-gray-200 bg-gray-50/80 text-gray-400 dark:border-gray-700 dark:bg-gray-900/60 dark:text-gray-500';
        }

        return 'border-gray-200 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10';
    },
    questionIdValue(question) {
        return question.persistedId || '';
    },
    questionExistingMediaValue(question) {
        return question.existing_media_id || '';
    },
    questionExistingMediaField(question) {
        return mediaFieldName('existing_media', this.questionExistingMediaValue(question));
    },
    questionTempMediaValue(question) {
        return question.temp_image_id || '';
    },
    questionTempMediaField(question) {
        return mediaFieldName('temp_image', this.questionTempMediaValue(question));
    },
    questionRemoveImageValue(question) {
        return question.remove_image ? 1 : 0;
    },
    questionCorrectBoolValue(question) {
        if (question.correct_bool === true) {
            return 1;
        }

        if (question.correct_bool === false) {
            return 0;
        }

        return '';
    },
    questionsCountLabel() {
        const count = this.questions.length;
        const template = count === 1
            ? (this.labels.count || ':count question')
            : (this.labels.countPlural || ':count questions');

        return template.replace(':count', String(count));
    },
});

const ONLINE_QUIZ_CONTROL_ORDER = ['card', 'text', 'image', 'option_a', 'option_b', 'option_c', 'option_d', 'correct', 'time', 'points'];

window.onlineQuizSubjectForm = (config = {}) => ({
    ...questionImageReuse(config.imageReuse),
    subjects: [],
    themePresets: [],
    coverUploadUrl: String(config.coverUploadUrl || ''),
    questionImageUploadUrl: String(config.questionImageUploadUrl || ''),
    mediaStateUrlTemplate: String(config.mediaStateUrlTemplate || ''),
    tempMediaDeleteUrlTemplate: String(config.tempMediaDeleteUrlTemplate || ''),
    imageMaxKb: Math.max(1, Number(config.imageMaxKb || 10240)),
    coverMaxKb: Math.max(1, Number(config.coverMaxKb || config.imageMaxKb || 10240)),
    labels: config.labels || {},
    locale: String(config.locale || document.documentElement.lang || 'en'),
    minQuestions: Math.max(1, Number(config.minQuestions || 1)),
    maxQuestions: Math.max(1, Number(config.maxQuestions || 100)),
    defaultTimeLimit: Math.max(5, Number(config.defaults?.timeLimit || 20)),
    defaultPoints: Math.max(100, Number(config.defaults?.points || 1000)),
    coverPreviewUrl: '',
    coverMediaId: '',
    existingCoverMediaId: '',
    existingCoverPreviewUrl: '',
    coverIsTemporary: false,
    hasExistingCover: false,
    removeCover: false,
    coverUploading: false,
    coverProcessing: false,
    coverError: '',
    submissionAttempted: false,
    submitting: false,
    revealedKey: '',
    serverErrors: [],
    touchedFields: {
        name: false,
        language: false,
        grade: false,
        subject: false,
    },
    validationErrors: {},
    nextQuestionUid: 1,
    optionKeys: ['a', 'b', 'c', 'd'],
    questions: [],
    form: {
        name: '',
        description: '',
        language: document.documentElement.lang || 'uz',
        grade_id: '',
        grade_ids: [],
        subject_id: '',
        visibility: 'public',
        theme: {
            preset: 'yellow',
            background_color: '#F6B90A',
            accent_color: '#4A2A00',
            surface_color: '#FFF1B8',
            use_cover_image: false,
        },
    },
    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.submitting = false;
            }
        });
        this.themePresets = this.normalizeThemePresets(config.themePresets || []);
        this.subjects = this.normalizeSubjects(config.subjects || []);
        this.validationErrors = this.normalizeValidationErrors(config.validationErrors || {});
        this.applyInitial(config.initial || {});
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        window.typedPage?.keepTypedPage({
            root: this.$root,
            read: () => this.typedState(),
            write: (state, options) => this.writeTypedState(state, options),
            essence: (state) => this.typedEssence(state),
            sending: () => this.submitting,
        });
        this.initServerErrors(config.serverErrors);
    },
    typedState() {
        const { name, description, language, grade_ids, subject_id, visibility } = this.form;

        return {
            form: { name, description, language, grade_ids: [...grade_ids], subject_id, visibility },
            removeCover: this.removeCover,
            cover: this.coverMediaValue() === '' || this.coverUploading ? null : { id: this.coverMediaId, preview: this.coverPreviewUrl },
            questions: this.questions.map((question) => ({
                question_id: question.question_id,
                question_text: question.question_text,
                option_a: question.option_a,
                option_b: question.option_b,
                option_c: question.option_c,
                option_d: question.option_d,
                correct_option: question.correct_option,
                time_limit_sec: question.time_limit_sec,
                points: question.points,
                temp_image_id: question.temp_image_id,
                remove_image: question.remove_image,
                imagePreviewUrl: question.temp_image_id ? this.questionServerPreviewValue(question) : '',
                imageName: question.temp_image_id ? question.imageName : '',
            })),
        };
    },
    writeTypedState(state, { spent }) {
        const stored = new Map(this.questions.filter((question) => question.question_id).map((question) => [question.question_id, question]));

        this.form = { ...this.form, ...state.form };
        this.syncPrimaryGrade();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
        this.removeCover = state.removeCover;

        if (state.cover && !spent) {
            this.coverMediaId = state.cover.id;
            this.coverPreviewUrl = state.cover.preview;
            this.coverIsTemporary = true;
        } else if (state.removeCover) {
            this.coverPreviewUrl = '';
        }

        this.questions = state.questions.map((row) => {
            const saved = row.question_id ? stored.get(row.question_id) : null;
            const picture = {
                existing_media_id: saved?.existing_media_id,
                existingImagePreviewUrl: saved?.existingImagePreviewUrl,
                existingImageName: saved?.existingImageName,
            };

            return this.createQuestion(row.temp_image_id && !spent ? { ...row, ...picture } : {
                ...row,
                ...picture,
                temp_image_id: '',
                imagePreviewUrl: saved?.existingImagePreviewUrl,
                imageName: saved?.existingImageName,
            });
        });
    },
    typedEssence(state) {
        const { name, description, language, grade_ids, subject_id, visibility } = state.form;

        return [
            name, description, language, [...grade_ids].sort(), subject_id, visibility,
            state.questions.map((row) => [row.question_text, row.option_a, row.option_b, row.option_c, row.option_d, row.correct_option, row.time_limit_sec, row.points]),
        ];
    },
    applyInitial(initial) {
        this.form = {
            ...this.form,
            name: String(initial.name || ''),
            description: String(initial.description || ''),
            language: String(initial.language || this.form.language || 'uz'),
            grade_id: initial.grade_id ? String(initial.grade_id) : '',
            grade_ids: this.normalizeGradeIds(initial.grade_ids || (initial.grade_id ? [initial.grade_id] : [])),
            subject_id: initial.subject_id ? String(initial.subject_id) : '',
            visibility: initial.visibility === 'private' ? 'private' : 'public',
            theme: this.normalizeTheme(initial.theme || this.form.theme || {}),
        };
        this.syncPrimaryGrade();
        this.coverPreviewUrl = String(initial.coverPreviewUrl || '');
        this.coverMediaId = initial.coverMediaId ? String(initial.coverMediaId) : '';
        this.existingCoverMediaId = initial.existingCoverMediaId ? String(initial.existingCoverMediaId) : '';
        this.existingCoverPreviewUrl = String(initial.existingCoverPreviewUrl || '');
        this.coverIsTemporary = Boolean(initial.coverIsTemporary);
        this.hasExistingCover = Boolean(initial.hasExistingCover || this.existingCoverMediaId || this.existingCoverPreviewUrl);
        this.removeCover = Boolean(initial.removeCover);
        this.coverUploading = false;
        this.coverError = '';
        this.questions = this.normalizeQuestions(initial.questions || []);

        if (this.questions.length === 0) {
            this.questions.push(this.createQuestion());
        }
    },
    normalizeValidationErrors(errors) {
        return Object.entries(errors || {}).reduce((carry, [key, messages]) => {
            if (typeof key !== 'string' || key.trim() === '') {
                return carry;
            }

            const firstMessage = Array.isArray(messages) ? messages.find((message) => typeof message === 'string' && message.trim() !== '') : messages;
            if (typeof firstMessage === 'string' && firstMessage.trim() !== '') {
                carry[key] = firstMessage.trim();
            }

            return carry;
        }, {});
    },
    normalizeQuestions(questions) {
        const rows = Array.isArray(questions) ? questions : Object.values(questions || {});

        return rows.map((question) => this.createQuestion(question));
    },
    createQuestion(seed = {}) {
        const uid = this.nextQuestionUid;
        this.nextQuestionUid += 1;

        const seedTempImageId = mediaReference(seed?.temp_image_uuid, seed?.temp_image_id);
        // A replay carries the temporary upload's url in the current fields, and a temporary url is
        // not the saved picture: naming it the saved one would make a refusal fall back to a url
        // the server has already purged. Only a slot with no temporary upload can lend its own url.
        const seedImageIsSaved = seedTempImageId === '';

        return {
            uid,
            question_id: seed?.question_id ? Number(seed.question_id) : null,
            existing_media_id: mediaReference(seed?.existing_media_uuid, seed?.existing_media_id),
            existingImageName: String(
                seed?.existingImageName
                || seed?.existing_image_name
                || (seedImageIsSaved ? (seed?.imageName || seed?.image_name) : '')
                || '',
            ),
            existingImagePreviewUrl: String(
                seed?.existingImagePreviewUrl
                || seed?.existing_image_preview_url
                || (seedImageIsSaved
                    ? (seed?.imageServerPreviewUrl
                        || seed?.image_server_preview_url
                        || seed?.imagePreviewUrl
                        || seed?.image_preview_url)
                    : '')
                || '',
            ),
            temp_image_id: seedTempImageId,
            remove_image: seed?.remove_image === true || seed?.remove_image === '1' || seed?.remove_image === 1,
            imagePreviewUrl: seed?.remove_image === true || seed?.remove_image === '1' || seed?.remove_image === 1
                ? ''
                : String(seed?.imagePreviewUrl || seed?.image_preview_url || seed?.existingImagePreviewUrl || seed?.existing_image_preview_url || ''),
            imageServerPreviewUrl: seed?.remove_image === true || seed?.remove_image === '1' || seed?.remove_image === 1
                ? ''
                : String(seed?.imageServerPreviewUrl || seed?.image_server_preview_url || seed?.imagePreviewUrl || seed?.image_preview_url || seed?.existingImagePreviewUrl || seed?.existing_image_preview_url || ''),
            imageLocalPreviewUrl: '',
            imageName: seed?.remove_image === true || seed?.remove_image === '1' || seed?.remove_image === 1
                ? ''
                : String(seed?.imageName || seed?.image_name || seed?.existingImageName || seed?.existing_image_name || ''),
            imageUploading: false,
            imageProcessing: false,
            imageError: '',
            touchedFields: seed?.touchedFields && typeof seed.touchedFields === 'object' ? { ...seed.touchedFields } : {},
            question_text: String(seed?.question_text || ''),
            option_a: String(seed?.option_a || ''),
            option_b: String(seed?.option_b || ''),
            option_c: String(seed?.option_c || ''),
            option_d: String(seed?.option_d || ''),
            correct_option: seed?.correct_option !== null && seed?.correct_option !== '' && [0, 1, 2, 3].includes(Number(seed?.correct_option))
                ? Number(seed.correct_option)
                : null,
            time_limit_sec: this.seedNumber(seed?.time_limit_sec, this.defaultTimeLimit),
            points: this.seedNumber(seed?.points, this.defaultPoints),
        };
    },
    seedNumber(value, fallback) {
        if (value === undefined) {
            return fallback;
        }

        if (typeof value === 'number') {
            return value;
        }

        return typeof value === 'string' ? value : '';
    },
    normalizeSubjects(subjects) {
        return (Array.isArray(subjects) ? subjects : Object.values(subjects || {}))
            .map((subject) => ({
                id: String(subject?.id ?? ''),
                name: String(subject?.name ?? ''),
                grade_id: subject?.grade_id ?? null,
                grade_ids: (Array.isArray(subject?.grade_ids) ? subject.grade_ids : Object.values(subject?.grade_ids || {}))
                    .map((gradeId) => String(gradeId))
                    .filter((gradeId) => gradeId !== ''),
                is_fallback: subject?.is_fallback === true || String(subject?.id ?? '') === 'other',
            }))
            .filter((subject) => subject.id !== '' && subject.name !== '');
    },
    normalizeThemePresets(presets) {
        return (Array.isArray(presets) ? presets : Object.values(presets || {}))
            .map((preset) => ({
                id: String(preset?.id || '').trim().toLowerCase(),
                background_color: this.normalizeHexColor(preset?.background_color, '#F6B90A'),
                accent_color: this.normalizeHexColor(preset?.accent_color, '#4A2A00'),
                surface_color: this.normalizeHexColor(preset?.surface_color, '#FFF1B8'),
            }))
            .filter((preset) => preset.id !== '');
    },
    normalizeHexColor(value, fallback = '#FFFFFF') {
        const color = String(value || '').trim().toUpperCase();
        return /^#[0-9A-F]{6}$/.test(color)
            ? color
            : String(fallback || '#FFFFFF').trim().toUpperCase();
    },
    fallbackThemePreset() {
        return this.themePresets[0] || {
            id: 'yellow',
            background_color: '#F6B90A',
            accent_color: '#4A2A00',
            surface_color: '#FFF1B8',
        };
    },
    presetById(presetId) {
        const safeId = String(presetId || '').trim().toLowerCase();
        return this.themePresets.find((preset) => preset.id === safeId) || null;
    },
    normalizeTheme(theme = {}) {
        const requestedPreset = String(theme?.preset || 'yellow').trim().toLowerCase() || 'yellow';
        const fallbackPreset = this.presetById(requestedPreset) || this.fallbackThemePreset();
        const preset = requestedPreset === 'custom' ? 'custom' : fallbackPreset.id;

        return {
            preset,
            background_color: this.normalizeHexColor(theme?.background_color, fallbackPreset.background_color),
            accent_color: this.normalizeHexColor(theme?.accent_color, fallbackPreset.accent_color),
            surface_color: this.normalizeHexColor(theme?.surface_color, fallbackPreset.surface_color),
            use_cover_image: theme?.use_cover_image === true
                || theme?.use_cover_image === 1
                || theme?.use_cover_image === '1',
        };
    },
    setThemePreset(presetId) {
        const safeId = String(presetId || '').trim().toLowerCase();
        if (safeId === 'custom') {
            this.form.theme = {
                ...this.normalizeTheme(this.form.theme),
                preset: 'custom',
            };
            return;
        }

        const preset = this.presetById(safeId) || this.fallbackThemePreset();
        this.form.theme = {
            ...this.normalizeTheme(this.form.theme),
            preset: preset.id,
            background_color: preset.background_color,
            accent_color: preset.accent_color,
            surface_color: preset.surface_color,
        };
    },
    isThemePresetSelected(presetId) {
        return String(this.form.theme?.preset || '').trim().toLowerCase() === String(presetId || '').trim().toLowerCase();
    },
    themeUsesCustomColors() {
        return this.isThemePresetSelected('custom');
    },
    themeField(field) {
        return `theme[${field}]`;
    },
    themeTextColor(backgroundColor) {
        const color = this.normalizeHexColor(backgroundColor, '#F6B90A').slice(1);
        const red = parseInt(color.slice(0, 2), 16);
        const green = parseInt(color.slice(2, 4), 16);
        const blue = parseInt(color.slice(4, 6), 16);
        const brightness = ((red * 299) + (green * 587) + (blue * 114)) / 1000;

        return brightness >= 150 ? '#111827' : '#F8FAFC';
    },
    themePreviewBackground(theme) {
        const currentTheme = this.normalizeTheme(theme || this.form.theme || {});
        const coverUrl = this.form.theme?.use_cover_image && this.hasCoverImage()
            ? String(this.coverPreviewUrl || '').replace(/'/g, '\\\'')
            : '';

        if (coverUrl !== '') {
            return `linear-gradient(135deg, ${currentTheme.background_color}CC, ${currentTheme.accent_color}B8), url('${coverUrl}') center/cover`;
        }

        return `linear-gradient(135deg, ${currentTheme.background_color}, ${currentTheme.accent_color})`;
    },
    themePreviewStyle(theme = null) {
        const currentTheme = this.normalizeTheme(theme || this.form.theme || {});

        return {
            background: this.themePreviewBackground(currentTheme),
            color: this.themeTextColor(currentTheme.background_color),
        };
    },
    themeCardStyle(theme = null) {
        const currentTheme = this.normalizeTheme(theme || this.form.theme || {});

        return {
            background: `linear-gradient(135deg, ${currentTheme.background_color}, ${currentTheme.accent_color})`,
        };
    },
    themePresetLabel(presetId) {
        const key = String(presetId || '').trim().toLowerCase();
        const labels = {
            yellow: this.labels.themeYellow || 'Yellow',
            spring: this.labels.themeSpring || 'Spring',
            ocean: this.labels.themeOcean || 'Ocean',
            berry: this.labels.themeBerry || 'Berry',
            midnight: this.labels.themeMidnight || 'Midnight',
            custom: this.labels.themeCustom || 'Custom',
        };

        return labels[key] || key;
    },
    normalizeGradeIds(values) {
        return (Array.isArray(values) ? values : Object.values(values || {}))
            .map((gradeId) => String(gradeId ?? '').trim())
            .filter((gradeId) => gradeId !== '')
            .filter((gradeId, index, items) => items.indexOf(gradeId) === index);
    },
    selectedGradeIds() {
        const values = this.normalizeGradeIds(this.form.grade_ids);

        if (values.length > 0) {
            return values;
        }

        return this.form.grade_id ? [String(this.form.grade_id)] : [];
    },
    syncPrimaryGrade() {
        const grades = this.selectedGradeIds();
        this.form.grade_ids = grades;
        this.form.grade_id = grades[0] || '';
    },
    primaryGradeId() {
        return this.selectedGradeIds()[0] || '';
    },
    gradeSelected(gradeId) {
        return this.selectedGradeIds().includes(String(gradeId || ''));
    },
    toggleGrade(gradeId) {
        const nextGradeId = String(gradeId || '').trim();
        if (nextGradeId === '') {
            return;
        }

        this.markFieldTouched('grade');

        const selected = new Set(this.selectedGradeIds());
        if (selected.has(nextGradeId)) {
            selected.delete(nextGradeId);
        } else {
            selected.add(nextGradeId);
        }

        this.form.grade_ids = Array.from(selected);
        this.syncPrimaryGrade();
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();
    },
    availableSubjects() {
        if (this.selectedGradeIds().length === 0) {
            return [];
        }

        const subjects = this.realAvailableSubjects();
        const fallback = this.fallbackSubjectOption();

        if (fallback) {
            return subjects.some((subject) => subject.id === fallback.id)
                ? subjects
                : [...subjects, fallback];
        }

        return subjects;
    },
    realAvailableSubjects() {
        if (this.selectedGradeIds().length === 0) {
            return [];
        }

        return this.subjects
            .filter((subject) => !subject.is_fallback)
            .filter((subject) => this.subjectMatchesGrade(subject));
    },
    fallbackSubjectOption() {
        return this.subjects.find((subject) => subject.is_fallback) || null;
    },
    subjectMatchesGrade(subject) {
        const selectedGradeIds = this.selectedGradeIds();
        if (selectedGradeIds.length === 0) {
            return false;
        }

        const gradeIds = Object.values(subject?.grade_ids || []).map((value) => String(value)).filter((value) => value !== '');
        if (gradeIds.length > 0) {
            return selectedGradeIds.some((gradeId) => gradeIds.includes(gradeId));
        }

        if (subject?.grade_id === null || subject?.grade_id === undefined || subject?.grade_id === '') {
            return false;
        }

        return selectedGradeIds.includes(String(subject.grade_id));
    },
    syncSubjectSelection() {
        this.syncPrimaryGrade();

        if (this.selectedGradeIds().length === 0) {
            this.form.subject_id = '';
            return;
        }

        const availableSubjects = this.availableSubjects();
        const fallback = this.fallbackSubjectOption();
        const subjectId = String(this.form.subject_id || '');

        if (!subjectId) {
            if (fallback && availableSubjects.length === 1 && availableSubjects[0].id === fallback.id) {
                this.form.subject_id = fallback.id;
            }

            return;
        }

        if (!availableSubjects.some((subject) => subject.id === subjectId)) {
            this.form.subject_id = fallback && availableSubjects.length === 1 && availableSubjects[0].id === fallback.id
                ? fallback.id
                : '';
        }
    },
    syncSubjectSelectElement() {
        this.$nextTick(() => {
            const select = this.$refs.subjectSelect;
            const value = String(this.form.subject_id || '');

            if (!select) {
                return;
            }

            select.value = value;

            if (select._x_model?.set) {
                select._x_model.set(value);
            }
        });
    },
    playableQuestionCount() {
        return playableQuizQuestionCount(this.questions);
    },
    questionsCountLabel() {
        const count = this.playableQuestionCount();

        return choosePlural(this.labels.questions || ':count questions', count, this.locale)
            .replace(':count', String(count));
    },
    incompleteQuestionNumbers() {
        return this.questions
            .map((question, index) => (isPlayableQuizQuestion(question) ? 0 : index + 1))
            .filter((number) => number > 0);
    },
    showIncompleteQuestions() {
        if (this.incompleteQuestionNumbers().length === 0) {
            return false;
        }

        return this.atQuestionLimit() || (this.questions.length >= this.minQuestions && !this.isReadyForLive());
    },
    incompleteQuestionsLabel() {
        const numbers = this.incompleteQuestionNumbers();
        const list = numbers.slice(0, 5).join(', ') + (numbers.length > 5 ? ', …' : '');

        return choosePlural(this.labels.incompleteQuestions || ':count incomplete (:list)', numbers.length, this.locale)
            .replace(':count', String(numbers.length))
            .replace(':list', list);
    },
    goToIncompleteLabel() {
        const [first] = this.incompleteQuestionNumbers();

        return String(this.labels.goToIncompleteQuestion || 'Go to question :number')
            .replace(':number', String(first || ''));
    },
    goToFirstIncompleteQuestion() {
        const question = this.questions.find((item) => !isPlayableQuizQuestion(item));

        if (!question) {
            return;
        }

        ['option_a', 'option_b', 'correct_option'].forEach((field) => this.markQuestionTouched(question, field));

        const correct = Number.parseInt(String(question.correct_option ?? ''), 10);
        const blank = (field) => String(question[field] ?? '').trim() === '';
        const field = ['option_a', 'option_b'].find(blank)
            || (Number.isFinite(correct) ? `option_${this.optionKeys[Math.min(3, Math.max(0, correct))]}` : 'option_a');
        const input = document.getElementById(`onlineQuizOption${field.slice(-1).toUpperCase()}-${question.uid}`);

        input?.scrollIntoView({ block: 'center' });
        input?.focus({ preventScroll: true });
    },
    questionTitle(index) {
        return String(this.labels.questionLabel || 'Question :number')
            .replace(':number', String(index + 1));
    },
    questionSummary(question) {
        const timeLimit = Math.max(0, Number(question?.time_limit_sec || 0));
        const points = Math.max(0, Number(question?.points || 0));
        const time = `${timeLimit} ${this.labels.secondsSuffix || ''}`.trim();
        const score = `${points} ${this.labels.pointsSuffix || ''}`.trim();

        return `${time} / ${score}`;
    },
    minimumQuestionsLabel() {
        return String(this.labels.minimumQuestions || 'Minimum :count questions')
            .replace(':count', String(this.minQuestions));
    },
    readinessLabel() {
        return this.isReadyForLive()
            ? (this.labels.ready || 'Ready')
            : (this.labels.notReady || 'Not ready');
    },
    readinessHint() {
        if (this.isReadyForLive()) {
            return this.labels.ready || 'Ready';
        }

        const missing = Math.max(0, this.minQuestions - this.playableQuestionCount());
        const template = this.questions.length >= this.minQuestions
            ? (this.labels.completeMoreQuestions || 'Complete :count more questions before going live.')
            : (this.labels.needMoreQuestions || 'Add :count more questions before going live.');

        return choosePlural(template, missing, this.locale).replace(':count', String(missing));
    },
    isReadyForLive() {
        return this.playableQuestionCount() >= this.minQuestions;
    },
    optionPlaceholder(letter, optional = false) {
        const template = optional
            ? (this.labels.optionOptionalPlaceholder || 'Option :letter optional')
            : (this.labels.optionPlaceholder || 'Option :letter');

        return String(template).replace(':letter', String(letter || '').trim());
    },
    optionFieldLabel(field) {
        const suffix = String(field || '').replace('option_', '').toUpperCase();
        return this.optionPlaceholder(suffix);
    },
    questionField(index, field) {
        return `questions[${index}][${field}]`;
    },
    questionErrorPath(index, field) {
        return `questions.${index}.${field}`;
    },
    markFieldTouched(field) {
        const key = String(field || '').trim();

        if (key !== '' && Object.prototype.hasOwnProperty.call(this.touchedFields, key)) {
            this.touchedFields[key] = true;
        }
    },
    markQuestionTouched(question, field) {
        if (!question || typeof question !== 'object') {
            return;
        }

        const key = String(field || '').trim();
        if (key === '') {
            return;
        }

        question.touchedFields = {
            ...(question.touchedFields && typeof question.touchedFields === 'object' ? question.touchedFields : {}),
            [key]: true,
        };
    },
    shouldShowMetadataError(field) {
        return this.submissionAttempted || this.touchedFields[String(field || '').trim()] === true;
    },
    shouldShowQuestionError(question, field) {
        if (this.submissionAttempted) {
            return true;
        }

        const touched = question?.touchedFields && typeof question.touchedFields === 'object'
            ? question.touchedFields
            : {};
        const key = String(field || '').trim();

        return touched[key] === true;
    },
    clearQuestionErrors() {
        Object.keys(this.validationErrors || {}).forEach((key) => {
            if (key === 'questions' || key.startsWith('questions.')) {
                delete this.validationErrors[key];
            }
        });
    },
    clearFieldError(index, field) {
        delete this.validationErrors[this.questionErrorPath(index, field)];
        delete this.validationErrors.questions;
    },
    atQuestionLimit() {
        return this.questions.length >= this.maxQuestions;
    },
    questionLimitMessage() {
        return this.labels.limitReached || this.labels.maxReached || '';
    },
    addQuestion(trigger = null) {
        if (this.atQuestionLimit()) {
            window.dispatchEvent(new CustomEvent('toast', {
                detail: {
                    type: 'warning',
                    message: this.questionLimitMessage(),
                },
            }));
            return;
        }

        this.questions.push(this.createQuestion());
        delete this.validationErrors.questions;

        if (this.atQuestionLimit()) {
            this.$nextTick(() => this.focusQuestionLimitHint(trigger));
        }
    },
    focusQuestionLimitHint(trigger = null) {
        const hint = trigger?.parentElement?.querySelector('[data-question-limit-hint]')
            || this.$root.querySelector('[data-question-limit-hint]');

        hint?.focus({ preventScroll: true });
    },
    removeQuestion(index) {
        if (this.questions.length <= 1) {
            return;
        }

        this.clearQuestionImage(this.questions[index]);
        this.questions.splice(index, 1);
        this.clearQuestionErrors();
    },
    fieldError(index, field) {
        const serverError = this.validationErrors[this.questionErrorPath(index, field)];
        if (serverError) {
            if (serverError.includes('questions.')) {
                if (field === 'question_text') {
                    return this.labels.promptRequired || serverError;
                }

                if (field.startsWith('option_')) {
                    return String(this.labels.optionRequired || serverError).replace(':attribute', this.optionFieldLabel(field));
                }

                if (field === 'correct_option') {
                    return this.labels.correctOptionRequired || serverError;
                }
            }

            return serverError;
        }

        const question = this.questions[index];
        if (!question || !this.shouldShowQuestionError(question, field)) {
            return '';
        }

        return this.questionIssue(question, field);
    },
    questionIssue(question, field) {
        if (field === 'question_text') {
            const text = String(question?.question_text || '').trim();

            if (text === '') {
                return this.labels.promptRequired || '';
            }

            return this.lengthLimitError(text, 1000, this.labels.promptMax);
        }

        if (field.startsWith('option_')) {
            const text = String(question?.[field] || '').trim();

            if (text === '' && (field === 'option_a' || field === 'option_b')) {
                return String(this.labels.optionRequired || '').replace(':attribute', this.optionFieldLabel(field));
            }

            return this.lengthLimitError(text, 255, this.labels.optionMax);
        }

        if (field === 'correct_option') {
            return this.correctOptionPointsToFilled(question)
                ? ''
                : (this.labels.correctOptionRequired || '');
        }

        if (field === 'time_limit_sec') {
            return this.integerRangeError(question?.time_limit_sec, 5, 120, this.labels.timeInteger, this.labels.timeRange);
        }

        if (field === 'points') {
            return this.integerRangeError(question?.points, 100, 5000, this.labels.pointsInteger, this.labels.pointsRange);
        }

        return '';
    },
    integerRangeError(value, min, max, integerLabel, rangeLabel) {
        const raw = typeof value === 'number' || typeof value === 'string' ? String(value).trim() : '';

        if (!/^[+-]?(0|[1-9]\d*)$/.test(raw)) {
            return integerLabel || rangeLabel || '';
        }

        const number = Number(raw);

        return number >= min && number <= max ? '' : (rangeLabel || '');
    },
    lengthLimitError(value, limit, label) {
        return Array.from(String(value || '')).length > limit ? String(label || '').replace(':max', String(limit)) : '';
    },
    csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.content || '';
    },
    uploadHeaders() {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Locale': document.documentElement.lang || '',
        };

        const token = this.csrfToken();
        if (token) {
            headers['X-CSRF-TOKEN'] = token;
        }

        return headers;
    },
    tempMediaDeleteUrl(mediaId) {
        return temporaryMediaDeleteUrl(this.tempMediaDeleteUrlTemplate, mediaId);
    },
    deleteTemporaryMedia(mediaId) {
        return destroyTemporaryMedia(this.tempMediaDeleteUrlTemplate, mediaId, this.uploadHeaders());
    },
    firstErrorMessage(payload) {
        if (!payload || typeof payload !== 'object') {
            return '';
        }

        if (typeof window.edugamesFirstPayloadError === 'function') {
            return window.edugamesFirstPayloadError(payload) || '';
        }

        if (typeof payload.message === 'string' && payload.message.trim() !== '') {
            return payload.message.trim();
        }

        const errors = Object.values(payload.errors || {}).flat();
        const first = errors[0];

        if (typeof first === 'string') {
            return first;
        }

        return first && typeof first === 'object' && typeof first.message === 'string' ? first.message : '';
    },
    questionHasImage(question) {
        if (question?.temp_image_id) {
            return true;
        }

        if (question?.remove_image) {
            return false;
        }

        return Boolean(
            question?.imagePreviewUrl
            || question?.imageName
            || question?.existingImagePreviewUrl
            || question?.existingImageName
            || question?.existing_media_id,
        );
    },
    imageStatusLabel(question) {
        if (question?.imageUploading) {
            return this.labels.imageUploading || 'Uploading...';
        }

        return this.labels.imageSelected || 'Image selected';
    },
    imagePreviewAlt(question, index) {
        return String(question?.question_text || '').trim() || this.questionTitle(index);
    },
    releaseQuestionMedia(question) {
        return releaseSharedQuestionMedia(this.questions, question, (mediaId) => this.deleteTemporaryMedia(mediaId));
    },
    imageReuseKey(question) {
        return String(question?.uid ?? '');
    },
    imageReuseCandidates(source) {
        return this.questions.filter((question) => question !== source);
    },
    imageReuseUploadReady() {
        return this.questionImageUploadUrl !== '';
    },
    imageReuseSourceReady(question) {
        return !this.validationErrors[this.questionErrorPath(this.questions.indexOf(question), 'image')];
    },
    imageReuseRowTitle(row) {
        return this.questionTitle(this.questions.indexOf(row));
    },
    imageReusePromptText(row) {
        return row?.question_text;
    },
    afterImageReuseTarget(target) {
        this.clearFieldError(this.questions.indexOf(target), 'image');
    },
    afterImageReuse() {},
    questionExistingMediaValue(question) {
        return question?.existing_media_id || '';
    },
    questionExistingMediaField(question) {
        return mediaFieldName('existing_media', this.questionExistingMediaValue(question));
    },
    questionTempMediaValue(question) {
        return question?.temp_image_id || '';
    },
    questionTempMediaField(question) {
        return mediaFieldName('temp_image', this.questionTempMediaValue(question));
    },
    questionServerPreviewValue(question) {
        const serverPreview = String(question?.imageServerPreviewUrl || '').trim();
        const preview = String(question?.imagePreviewUrl || '').trim();

        if (serverPreview !== '') {
            return serverPreview;
        }

        return preview.startsWith('blob:') || preview.startsWith('data:') ? '' : preview;
    },
    questionRemoveImageValue(question) {
        return question?.remove_image ? 1 : 0;
    },
    hasCorrectOptionSelection(value) {
        if (value === '' || value === null || value === undefined) {
            return false;
        }

        const normalized = Number(value);

        return Number.isInteger(normalized) && normalized >= 0 && normalized <= 3;
    },
    isOptionSelected(question, optionIndex) {
        return this.hasCorrectOptionSelection(question?.correct_option)
            && Number(question.correct_option) === optionIndex;
    },
    correctOptionPointsToFilled(question) {
        if (!this.hasCorrectOptionSelection(question?.correct_option)) {
            return false;
        }

        const field = `option_${this.optionKeys[Number(question.correct_option)] || ''}`;

        return String(question?.[field] || '').trim() !== '';
    },
    questionCorrectOptionValue(question) {
        return this.hasCorrectOptionSelection(question?.correct_option)
            ? Number(question.correct_option)
            : '';
    },
    optionSelectable(question, field) {
        return String(question?.[field] || '').trim() !== '';
    },
    handleOptionInput(question, field) {
        const optionIndex = this.optionKeys.indexOf(String(field || '').replace('option_', ''));
        if (optionIndex < 0) {
            return;
        }

        if (!this.optionSelectable(question, field) && Number(question?.correct_option) === optionIndex) {
            question.correct_option = null;
        }
    },
    setCorrectOption(question, optionIndex, field) {
        if (!this.optionSelectable(question, field)) {
            return;
        }

        this.markQuestionTouched(question, 'correct_option');
        question.correct_option = optionIndex;
    },
    optionCardClass(question, optionIndex, field) {
        const selected = this.isOptionSelected(question, optionIndex);
        const ready = this.optionSelectable(question, field);

        if (this.isMarked(this.questionErrorKey(question, field))) {
            return 'border-error-400 bg-white text-gray-700 ring-3 ring-error-500/20 dark:border-error-500/50 dark:bg-gray-900 dark:text-gray-200';
        }

        if (selected && ready) {
            return 'border-success-400 bg-success-50 text-success-800 ring-3 ring-success-500/10 dark:border-success-500/40 dark:bg-success-500/10 dark:text-success-200';
        }

        if (!ready) {
            return 'border-gray-200 bg-gray-50/80 text-gray-400 dark:border-gray-700 dark:bg-gray-900/60 dark:text-gray-500';
        }

        return 'border-gray-200 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10';
    },
    optionCheckClass(question, optionIndex, field) {
        const selected = this.isOptionSelected(question, optionIndex);
        const ready = this.optionSelectable(question, field);

        if (selected && ready) {
            return 'border-success-500 bg-success-500 text-white';
        }

        if (!ready) {
            return 'border-gray-300 bg-white text-transparent dark:border-gray-600 dark:bg-gray-900';
        }

        return 'border-gray-300 bg-white text-transparent dark:border-gray-600 dark:bg-gray-900';
    },
    nameIssue() {
        const value = String(this.form.name || '').trim();

        if (value === '') {
            return this.labels.titleRequired || '';
        }

        if (value.length < 3) {
            return this.labels.titleMin || '';
        }

        return this.lengthLimitError(value, 180, this.labels.titleMax);
    },
    descriptionIssue() {
        return this.lengthLimitError(String(this.form.description || '').trim(), 500, this.labels.descriptionMax);
    },
    languageIssue() {
        return String(this.form.language || '').trim() === ''
            ? (this.labels.languageRequired || '')
            : '';
    },
    gradeIssue() {
        return this.selectedGradeIds().length === 0
            ? (this.labels.gradeRequired || '')
            : '';
    },
    subjectIssue() {
        const subjectId = String(this.form.subject_id || '').trim();

        if (subjectId === '') {
            return this.labels.subjectRequired || '';
        }

        if (subjectId === 'other' || this.selectedGradeIds().length === 0) {
            return '';
        }

        return this.availableSubjects().some((subject) => subject.id === subjectId)
            ? ''
            : (this.labels.subjectGrade || this.labels.subjectRequired || '');
    },
    questionsIssue() {
        if (this.questions.length < 1) {
            return this.labels.addQuestion || '';
        }

        return this.questions.length > this.maxQuestions ? this.questionLimitMessage() : '';
    },
    titleError() {
        return this.shouldShowMetadataError('name') ? this.nameIssue() : '';
    },
    descriptionError() {
        return this.submissionAttempted ? this.descriptionIssue() : '';
    },
    languageError() {
        return this.shouldShowMetadataError('language') ? this.languageIssue() : '';
    },
    gradeError() {
        return this.shouldShowMetadataError('grade') ? this.gradeIssue() : '';
    },
    subjectError() {
        return this.shouldShowMetadataError('subject') ? this.subjectIssue() : '';
    },
    questionsError() {
        return this.submissionAttempted ? this.questionsIssue() : '';
    },
    builderNode(selector) {
        return this.$root?.querySelector?.(selector) || null;
    },
    builderField(name) {
        return this.builderNode(`[data-builder-field="${name}"]`);
    },
    builderItem(uid) {
        const nodes = this.$root?.querySelectorAll?.('[data-builder-item]') || [];

        return Array.from(nodes).find((node) => node.dataset?.builderItem === String(uid)) || null;
    },
    questionErrorKey(question, control) {
        return `oq.${question?.uid}.${control}`;
    },
    isMarked(key) {
        return this.revealedKey !== '' && this.revealedKey === key && this.collectErrors().some((entry) => entry.key === key);
    },
    isQuestionMarked(question) {
        return this.revealedKey.startsWith(`oq.${question?.uid}.`) && this.isMarked(this.revealedKey);
    },
    showsServerError(key, clientMessage) {
        return !clientMessage && this.serverErrors.some((entry) => entry.key === key && entry.isActive?.() !== false);
    },
    fieldTarget(key, rank, focus = null) {
        return {
            key,
            order: [rank, -1, 0],
            scrollTo: 'anchor',
            resolveAnchor: () => this.builderField(key),
            resolveFocus: () => (focus ? this.builderNode(focus) : null),
        };
    },
    questionTarget(question, index, control) {
        const uid = question?.uid;
        const focus = {
            card: null,
            text: `#onlineQuizQuestionText-${uid}`,
            image: '[data-builder-image]',
            option_a: `#onlineQuizOptionA-${uid}`,
            option_b: `#onlineQuizOptionB-${uid}`,
            option_c: `#onlineQuizOptionC-${uid}`,
            option_d: `#onlineQuizOptionD-${uid}`,
            correct: '[data-builder-correct]:not(:disabled)',
            time: `#onlineQuizTime-${uid}`,
            points: `#onlineQuizPoints-${uid}`,
        }[control];

        return {
            key: this.questionErrorKey(question, control),
            order: [20, index, ONLINE_QUIZ_CONTROL_ORDER.indexOf(control)],
            resolveAnchor: () => this.builderItem(uid),
            resolveFocus: () => (focus ? this.builderItem(uid)?.querySelector?.(focus) || null : null),
        };
    },
    collectErrors() {
        const entries = [];
        const add = (target, message) => {
            if (message) {
                entries.push({ ...target, message });
            }
        };

        add(this.fieldTarget('name', 0, '#onlineQuizSubjectName'), this.nameIssue());
        add(this.fieldTarget('description', 1, '#onlineQuizSubjectDescription'), this.descriptionIssue());
        add(this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), this.gradeIssue());
        add(this.fieldTarget('cover', 3), this.coverUploading ? (this.labels.imageUploading || '') : '');
        add(this.fieldTarget('language', 4, '[data-builder-field="language"] button'), this.languageIssue());
        add(this.fieldTarget('subject', 5, '#subject_id'), this.subjectIssue());
        add(this.fieldTarget('questions', 10, '[data-builder-add-question]'), this.questionsIssue());

        this.questions.forEach((question, index) => {
            add(this.questionTarget(question, index, 'text'), this.questionIssue(question, 'question_text'));
            add(this.questionTarget(question, index, 'image'), question.imageUploading ? (this.labels.imageUploading || '') : '');
            this.optionKeys.forEach((key) => add(this.questionTarget(question, index, `option_${key}`), this.questionIssue(question, `option_${key}`)));
            add(this.questionTarget(question, index, 'correct'), this.questionIssue(question, 'correct_option'));
            add(this.questionTarget(question, index, 'time'), this.questionIssue(question, 'time_limit_sec'));
            add(this.questionTarget(question, index, 'points'), this.questionIssue(question, 'points'));
        });

        return mergeServerErrors(sortBuilderErrors(entries), this.serverErrors);
    },
    serverErrorTarget(key) {
        const meta = {
            name: ['name', 0, '#onlineQuizSubjectName', () => this.form.name],
            description: ['description', 1, '#onlineQuizSubjectDescription', () => this.form.description],
            language: ['language', 4, '[data-builder-field="language"] button', () => this.form.language],
            subject_id: ['subject', 5, '#subject_id', () => [this.form.subject_id, this.selectedGradeIds()]],
            visibility: ['visibility', 6, '[data-builder-field="visibility"] button', () => this.form.visibility],
            questions: ['questions', 10, '[data-builder-add-question]', () => this.questions.length],
        }[key];

        if (meta) {
            return { ...this.fieldTarget(meta[0], meta[1], meta[2]), snapshot: meta[3] };
        }

        if (key === 'grade_id' || key === 'grade_ids' || /^grade_ids\.\d+$/.test(key)) {
            return { ...this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), snapshot: () => this.selectedGradeIds() };
        }

        if (/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/.test(key)) {
            return { ...this.fieldTarget('cover', 3), snapshot: () => [this.coverMediaId, this.existingCoverMediaId, this.removeCover, this.coverPreviewUrl] };
        }

        const match = key.match(/^questions\.(\d+)\.([a-z_]+)$/);
        const question = match ? this.questions[Number(match[1])] : null;

        if (!question) {
            return null;
        }

        const field = match[2];
        const control = {
            question_id: 'card',
            question_text: 'text',
            correct_option: 'correct',
            time_limit_sec: 'time',
            points: 'points',
        }[field] || (/^option_[a-d]$/.test(field) ? field : 'image');

        return {
            ...this.questionTarget(question, Number(match[1]), control),
            snapshot: () => [
                question.question_text,
                question.option_a,
                question.option_b,
                question.option_c,
                question.option_d,
                question.correct_option,
                question.time_limit_sec,
                question.points,
                question.temp_image_id,
                question.existing_media_id,
                question.remove_image,
                Object.prototype.hasOwnProperty.call(this.validationErrors, key),
            ],
        };
    },
    initServerErrors(messages) {
        if (messages?.revision) {
            this.$nextTick(() => {
                void this.revealError({ resolveAnchor: () => this.builderNode('[data-builder-summary]') });
            });

            return;
        }

        const { entries, unmapped } = serverErrorEntries(messages, (key) => this.serverErrorTarget(key));

        this.serverErrors = entries;

        if (entries.length === 0 && unmapped === 0) {
            return;
        }

        this.submissionAttempted = true;
        const [first] = this.collectErrors();

        if (first) {
            this.$nextTick(() => {
                void this.revealError(first);
            });
        }
    },
    nextRender() {
        return new Promise((resolve) => this.$nextTick(resolve));
    },
    guardImplicitSubmit(event) {
        preventImplicitSubmit(event);
    },
    revealError(entry) {
        this.revealedKey = entry?.key || '';

        return revealBuilderError(entry, {
            notify: (message) => notifyBuilderError(message, window),
            tick: () => this.nextRender(),
            win: window,
        });
    },
    prepareForSubmit(event = null) {
        event?.preventDefault?.();

        if (this.submitting) {
            return false;
        }

        this.submissionAttempted = true;
        this.syncSubjectSelection();
        this.syncSubjectSelectElement();

        const errors = this.collectErrors();
        if (errors.length > 0) {
            void this.revealError(errors[0]);
            return false;
        }

        this.submitting = true;
        void this.postForm(event?.target || null);

        return false;
    },
    async postForm(form) {
        await this.nextRender();

        const errors = this.collectErrors();
        if (errors.length > 0) {
            this.submitting = false;
            void this.revealError(errors[0]);
            return false;
        }

        if (!form) {
            this.submitting = false;
            return false;
        }

        window.HTMLFormElement.prototype.submit.call(form);

        return true;
    },
    hasCoverImage() {
        return !this.removeCover && Boolean(this.coverPreviewUrl || this.coverMediaId || this.hasExistingCover);
    },
    coverMediaValue() {
        return this.coverIsTemporary && !this.removeCover ? this.coverMediaId : '';
    },
    coverMediaField() {
        return mediaFieldName('cover_media', this.coverMediaValue());
    },
    existingCoverMediaValue() {
        return !this.coverIsTemporary && !this.removeCover && this.hasExistingCover ? this.existingCoverMediaId : '';
    },
    existingCoverMediaField() {
        return mediaFieldName('existing_cover_media', this.existingCoverMediaValue());
    },
    coverStatusLabel() {
        if (this.coverUploading) {
            return this.labels.imageUploading || 'Uploading...';
        }

        return this.labels.coverSelected || 'Cover selected';
    },
    async uploadQuestionImage(question, event) {
        const file = event?.target?.files?.[0] || null;
        if (!file || !question) {
            return;
        }

        this.markQuestionTouched(question, 'image');
        this.clearFieldError(this.questions.indexOf(question), 'image');

        const uploadError = imageUploadError(file, this.imageMaxKb, this.labels);
        if (uploadError) {
            question.imageError = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousQuizImage = {
            tempImageId: String(question.temp_image_id || ''),
            previewUrl: String(question.imageServerPreviewUrl || question.existingImagePreviewUrl || ''),
            serverPreviewUrl: String(question.imageServerPreviewUrl || ''),
            imageName: String(question.imageName || ''),
            removeImage: question.remove_image === true,
        };
        let quizUploadAccepted = false;

        question.imageUploading = true;
        question.imageError = '';
        question.imageName = '';
        question.remove_image = false;

        const replaceMediaId = mediaHeldByOtherQuestion(this.questions, question, String(question.temp_image_id || ''))
            ? ''
            : String(question.temp_image_id || '');

        releaseQuestionPreviewUrl(this.questions, question);
        const localPreviewUrl = replaceObjectUrl(question, 'imageLocalPreviewUrl', file);
        if (localPreviewUrl !== '') {
            question.imagePreviewUrl = localPreviewUrl;
        }

        if (!this.questionImageUploadUrl) {
            question.imageUploading = false;
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (replaceMediaId !== '') {
            formData.append(mediaFieldName('replace_media', replaceMediaId), replaceMediaId);
        }

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.questionImageUploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            });

            if (!response.ok) {
                throw new Error(
                    this.firstErrorMessage(payload)
                    || this.labels.imageUploadFailed
                    || 'Image upload failed.',
                );
            }

            quizUploadAccepted = true;
            question.temp_image_id = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            question.imageServerPreviewUrl = String(payload?.data?.preview_url || question.imageServerPreviewUrl || '');
            question.imagePreviewUrl = String(question.imageLocalPreviewUrl || question.imagePreviewUrl || question.imageServerPreviewUrl || '');
            question.imageName = String(payload?.data?.original_name || '');
            question.remove_image = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followQuizImageState(question, previousQuizImage.removeImage);
            }
        } catch (error) {
            question.imageError = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            this.clearRefusedQuizImage(question, quizUploadAccepted ? null : previousQuizImage, previousQuizImage.removeImage);
        } finally {
            question.imageUploading = false;
        }
    },
    clearRefusedQuizImage(question, previous = null, removeImage = false) {
        releaseQuestionPreviewUrl(this.questions, question);
        question.imageLocalPreviewUrl = '';
        question.imageServerPreviewUrl = previous ? previous.serverPreviewUrl : '';
        question.temp_image_id = previous ? previous.tempImageId : '';
        question.imageName = previous ? previous.imageName : '';
        question.remove_image = removeImage === true;
        question.imagePreviewUrl = question.remove_image
            ? ''
            : (previous ? previous.previewUrl : String(question.existingImagePreviewUrl || ''));
    },
    async followQuizImageState(question, removeImage = false) {
        question.imageError = '';
        question.imageProcessing = true;

        const result = await watchTemporaryImage(this.mediaStateUrlTemplate, question.temp_image_id, this.uploadHeaders());

        question.imageProcessing = false;

        if (result.state === 'ready') {
            question.imageServerPreviewUrl = result.previewUrl;
            question.imagePreviewUrl = String(question.imageLocalPreviewUrl || result.previewUrl);

            return;
        }

        if (result.state === 'processing') {

            return;
        }

        question.imageError = result.message || this.labels.imageUploadFailed || '';
        this.clearRefusedQuizImage(question, null, removeImage);
    },
    clearQuestionImage(question) {
        if (!question) {
            return;
        }

        const hasExistingImage = Boolean(question.existing_media_id || question.existingImagePreviewUrl || question.existingImageName);
        const tempMediaId = this.releaseQuestionMedia(question);

        question.imageError = '';
        question.imageUploading = false;
        this.clearFieldError(this.questions.indexOf(question), 'image');

        if (tempMediaId !== '' && hasExistingImage) {
            question.imageName = question.existingImageName || '';
            question.imagePreviewUrl = question.existingImagePreviewUrl || '';
            question.imageServerPreviewUrl = question.existingImagePreviewUrl || '';
            question.remove_image = false;
        } else {
            question.imageName = '';
            question.imagePreviewUrl = '';
            question.imageServerPreviewUrl = '';
            question.remove_image = question.existing_media_id !== '' && tempMediaId === '';
        }
    },
    clearRefusedCover(previous = null, removeCover = false) {
        revokeObjectUrl(this.coverPreviewUrl);
        this.coverMediaId = previous ? previous.coverMediaId : '';
        this.coverIsTemporary = previous ? previous.coverIsTemporary : false;
        this.removeCover = removeCover === true;
        this.coverPreviewUrl = this.removeCover
            ? ''
            : (previous ? previous.coverPreviewUrl : String(this.existingCoverPreviewUrl || ''));
    },

    async followCoverImageState(removeCover = false) {
        this.coverError = '';
        this.coverProcessing = true;

        const result = await watchTemporaryImage(this.mediaStateUrlTemplate, this.coverMediaId, this.uploadHeaders());

        this.coverProcessing = false;

        if (result.state === 'ready') {
            this.coverPreviewUrl = result.previewUrl;

            return;
        }

        if (result.state === 'processing') {
            return;
        }

        this.coverError = result.message || this.labels.imageUploadFailed || '';
        this.clearRefusedCover(null, removeCover);
    },
    async uploadCoverImage(event) {
        const file = event?.target?.files?.[0] || null;
        if (!file) {
            return;
        }

        const uploadError = imageUploadError(file, this.coverMaxKb, this.labels);
        if (uploadError) {
            this.coverError = uploadError;
            if (event?.target) {
                event.target.value = '';
            }
            return;
        }

        const previousCover = {
            coverMediaId: String(this.coverMediaId || ''),
            coverIsTemporary: Boolean(this.coverIsTemporary),
            coverPreviewUrl: String(this.coverPreviewUrl || ''),
            removeCover: this.removeCover === true,
        };
        let coverAccepted = false;

        this.coverUploading = true;
        this.coverError = '';
        this.removeCover = false;

        if (window.URL?.createObjectURL) {
            this.coverPreviewUrl = window.URL.createObjectURL(file);
        }

        if (!this.coverUploadUrl) {
            this.coverUploading = false;
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        if (this.coverIsTemporary && this.coverMediaId) {
            formData.append(mediaFieldName('replace_media', this.coverMediaId), this.coverMediaId);
        }

        try {
            const { response, payload } = await requestJsonWithSessionRecovery(this.coverUploadUrl, {
                method: 'POST',
                headers: this.uploadHeaders(),
                body: formData,
            });

            if (!response.ok) {
                throw new Error(
                    this.firstErrorMessage(payload)
                    || this.labels.imageUploadFailed
                    || 'Image upload failed.',
                );
            }

            coverAccepted = true;
            this.coverMediaId = payload?.data?.media_uuid ? String(payload.data.media_uuid) : '';
            revokeObjectUrl(this.coverPreviewUrl);
            this.coverPreviewUrl = String(payload?.data?.preview_url || this.coverPreviewUrl || '');
            this.coverIsTemporary = true;
            this.removeCover = false;

            if (event?.target) {
                event.target.value = '';
            }

            if (String(payload?.data?.state || '') === 'processing') {
                await this.followCoverImageState(previousCover.removeCover);
            }
        } catch (error) {
            this.coverError = error?.message || this.labels.imageUploadFailed || 'Image upload failed.';
            this.clearRefusedCover(coverAccepted ? null : previousCover, previousCover.removeCover);
        } finally {
            this.coverUploading = false;
        }
    },
    clearCoverImage() {
        const tempMediaId = this.coverIsTemporary ? String(this.coverMediaId || '') : '';
        revokeObjectUrl(this.coverPreviewUrl);

        if (tempMediaId !== '') {
            void this.deleteTemporaryMedia(tempMediaId);
        }

        if (this.coverIsTemporary && this.hasExistingCover && this.existingCoverMediaId) {
            this.coverPreviewUrl = this.existingCoverPreviewUrl;
            this.coverMediaId = '';
            this.coverIsTemporary = false;
            this.coverUploading = false;
            this.coverError = '';
            this.removeCover = false;
            return;
        }

        this.coverPreviewUrl = '';
        this.removeCover = this.hasExistingCover && !this.coverIsTemporary;
        this.coverMediaId = '';
        this.coverIsTemporary = false;
        this.coverUploading = false;
        this.coverError = '';

        if (this.$refs.coverInput) {
            this.$refs.coverInput.value = '';
        }
    },
});

const startAlpine = () => {
    if (window.__edugamesAlpineStarted) {
        return;
    }

    window.__edugamesAlpineStarted = true;
    Alpine.start();
};

const alpineFactoryNamesInDocument = () => Array.from(document.querySelectorAll('[x-data]'))
    .map((element) => String(element.getAttribute('x-data') || '').trim().match(/^([A-Za-z_$][\w$]*)\s*\(/)?.[1] || '')
    .filter((name, index, names) => name !== '' && names.indexOf(name) === index);

const startAlpineWhenPageFactoriesAreReady = () => {
    const requiredFactories = alpineFactoryNamesInDocument();
    const missingFactories = () => requiredFactories.filter((name) => typeof window[name] !== 'function');

    if (missingFactories().length === 0) {
        startAlpine();
        return;
    }

    let checkFrame = 0;
    const finish = () => {
        if (checkFrame) {
            window.cancelAnimationFrame(checkFrame);
            checkFrame = 0;
        }

        window.removeEventListener('load', finish);
        startAlpine();
    };
    const check = () => {
        if (missingFactories().length === 0) {
            finish();
            return;
        }

        checkFrame = window.requestAnimationFrame(check);
    };

    window.addEventListener('load', finish, { once: true });
    checkFrame = window.requestAnimationFrame(check);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        initLandingScrollRestore();
        startAlpineWhenPageFactoriesAreReady();
    }, { once: true });
} else {
    initLandingScrollRestore();
    startAlpineWhenPageFactoriesAreReady();
}
