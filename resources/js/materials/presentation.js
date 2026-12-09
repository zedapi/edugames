import { jsonFetch, jsonHeaders, normalizeText, outcomeNotice, toast } from './utils';
import { awaitAttempt, pendingAttempt } from './attempt';

const KIND = 'presentation';
const PREVIEW_DEBOUNCE_MS = 200;

window.presentationMaterial = (config = {}) => ({
    owner: String(config.owner || ''),
    routes: config.routes || {},
    labels: config.labels || {},
    catalog: config.catalog || { grades: [], subjects: [], topics: [] },
    quickLanguages: Array.isArray(config.quickLanguages) ? config.quickLanguages : [],
    restLanguages: Array.isArray(config.restLanguages) ? config.restLanguages : [],
    languages: Array.isArray(config.languages) ? config.languages : [],
    templates: Array.isArray(config.templates) ? config.templates : [],
    templateFallback: String(config.templateFallback || ''),
    usage: config.usage || null,
    gated: Boolean(config.gated),
    busy: false,
    redirecting: false,
    waitingMessage: '',
    outcome: null,
    advancedOpen: false,
    topicModalOpen: false,
    topicSearch: '',
    otherField: '',
    otherGrade: '',
    otherSubject: '',
    subjectChoice: '',
    previewReady: false,
    previewTimer: null,
    previouslyFocusedElement: null,
    fieldErrors: { grade: '', subject: '', topic: '' },
    attemptId: '',
    form: {
        grade_id: '',
        grade_label: '',
        subject_id: '',
        subject_name: '',
        topic: '',
        lang: config.defaultLanguage || 'uz',
        theme: 'auto',
        level: 'school',
        brief: '',
        slide_count: 10,
    },
    init() {
        window.addEventListener('message', (event) => {
            if (event.origin !== window.location.origin || event.data?.type !== 'deck-preview-ready') {
                return;
            }

            this.previewReady = true;
            this.pushPreview();
        });

        ['theme', 'lang', 'grade_label', 'subject_name'].forEach((field) => {
            this.$watch(`form.${field}`, () => this.pushPreview());
        });

        this.$watch('form.topic', () => this.schedulePreview());

        this.resumePendingAttempt();
    },

    meterText() {
        const limit = this.usage?.limit;
        const used = Number(this.usage?.used || 0);

        if (this.usage?.unlimited || limit === null || limit === undefined) {
            return String(this.labels.meterUnlimited || '').replace(':used', String(used));
        }

        return String(this.labels.meter || '')
            .replace(':used', String(used))
            .replace(':limit', String(limit));
    },

    schedulePreview() {
        window.clearTimeout(this.previewTimer);
        this.previewTimer = window.setTimeout(() => this.pushPreview(), PREVIEW_DEBOUNCE_MS);
    },
    /**
     * The sample reads the registry this page was handed, so the frame can never
     * paint a template the gallery does not offer.
     */
    pushPreview() {
        const frame = this.$refs.preview;

        if (!this.previewReady || !frame?.contentWindow) {
            return;
        }

        const kicker = [this.form.grade_label, this.form.subject_name]
            .map((value) => normalizeText(value).trim())
            .filter(Boolean)
            .join(' · ');

        frame.contentWindow.postMessage({
            type: 'deck-preview',
            templates: this.templates.map((template) => template.id),
            theme: this.form.theme,
            fallback: this.templateFallback,
            lang: this.form.lang,
            kicker,
            title: normalizeText(this.form.topic).trim() || String(this.labels.previewTitle || ''),
        }, window.location.origin);
    },

    templateLabel(id) {
        if (!id || id === 'auto') {
            return this.labels.templateAuto || 'auto';
        }

        return this.templates.find((template) => template.id === id)?.label || id;
    },
    templateCountLabel() {
        return String(this.labels.templateCount || '').replace(':count', String(this.templates.length));
    },
    chooseTemplate(id) {
        if (this.busy || this.redirecting) return;
        this.form.theme = id;
    },

    languageLabel(value) {
        const match = this.languages.find((language) => language.code === value);
        return match?.native || String(value || '').toUpperCase() || '-';
    },

    gradeButtonLabel(grade) {
        const numeric = Number(grade?.number);
        if (Number.isFinite(numeric) && numeric >= 0) {
            return String(numeric);
        }

        const label = String(grade?.label || '').trim();
        const match = label.match(/\d+/);

        return match ? match[0] : label;
    },
    hasGrade() {
        return Boolean(this.form.grade_id || normalizeText(this.form.grade_label).trim());
    },
    customGrade() {
        return !this.form.grade_id && normalizeText(this.form.grade_label).trim() !== '';
    },
    resetSubject() {
        this.form.subject_id = '';
        this.form.subject_name = '';
        this.subjectChoice = '';
        this.otherSubject = '';
    },
    chooseGrade(grade) {
        if (this.busy || this.redirecting) return;
        this.otherField = '';
        this.otherGrade = '';
        this.fieldErrors.grade = '';
        this.form.grade_id = grade.id;
        this.form.grade_label = grade.label;
        this.resetSubject();
    },
    openOther(field) {
        if (this.busy || this.redirecting) return;
        this.otherField = field;

        if (field === 'grade') {
            this.form.grade_id = '';
            this.form.grade_label = normalizeText(this.otherGrade).trim();
            this.resetSubject();
        }

        this.$nextTick(() => this.$refs[field === 'grade' ? 'otherGradeInput' : 'otherSubjectInput']?.focus());
    },
    applyOtherGrade() {
        this.fieldErrors.grade = '';
        this.form.grade_id = '';
        this.form.grade_label = normalizeText(this.otherGrade).trim();
    },
    catalogSubjectMatchesGrade(subject, gradeId) {
        const normalizedGradeId = Number(gradeId || 0);
        if (!normalizedGradeId) {
            return false;
        }

        const gradeIds = Array.isArray(subject?.grade_ids)
            ? subject.grade_ids.map((id) => Number(id || 0)).filter((id) => id > 0)
            : [];

        if (gradeIds.includes(normalizedGradeId)) {
            return true;
        }

        return Number(subject?.grade_id || 0) === normalizedGradeId;
    },
    filteredSubjects() {
        const gradeId = Number(this.form.grade_id || 0);
        if (!gradeId) {
            return [];
        }

        return this.catalog.subjects.filter((subject) => this.catalogSubjectMatchesGrade(subject, gradeId));
    },
    applySubjectChoice() {
        this.fieldErrors.subject = '';

        if (this.subjectChoice === 'other') {
            this.form.subject_id = '';
            this.form.subject_name = normalizeText(this.otherSubject).trim();
            this.$nextTick(() => this.$refs.otherSubjectInput?.focus());

            return;
        }

        const subject = this.filteredSubjects().find((entry) => String(entry.id) === String(this.subjectChoice));

        this.form.subject_id = subject ? subject.id : '';
        this.form.subject_name = subject ? subject.label : '';
    },
    applyOtherSubject() {
        this.fieldErrors.subject = '';
        this.form.subject_id = '';
        this.form.subject_name = normalizeText(this.otherSubject).trim();
    },

    topicTimeline(topic) {
        if (!topic) {
            return '';
        }

        return [
            topic.quarter ? `${this.labels.quarter} ${topic.quarter}` : null,
            topic.week ? `${this.labels.week} ${topic.week}` : null,
        ].filter(Boolean).join(' · ');
    },
    filteredTopics() {
        const subjectId = Number(this.form.subject_id || 0);
        const gradeId = Number(this.form.grade_id || 0);
        const query = normalizeText(this.topicSearch).toLowerCase().trim();

        return this.catalog.topics.filter((topic) => {
            if (subjectId && Number(topic.subject_id) !== subjectId) return false;
            if (gradeId && topic.grade_id && Number(topic.grade_id) !== gradeId) return false;
            if (!query) return true;

            return normalizeText(topic.label).toLowerCase().includes(query);
        });
    },
    openTopicPicker() {
        if (this.busy || this.redirecting) return;
        this.previouslyFocusedElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        this.topicSearch = normalizeText(this.form.topic || '').trim();
        this.topicModalOpen = true;
        this.$nextTick(() => this.$refs.topicSearchInput?.focus());
    },
    closeTopicPicker({ restoreFocus = true } = {}) {
        this.topicModalOpen = false;

        if (restoreFocus && this.previouslyFocusedElement) {
            this.$nextTick(() => this.previouslyFocusedElement?.focus?.());
        }

        this.previouslyFocusedElement = null;
    },
    chooseCatalogTopic(topic) {
        this.form.topic = String(topic?.label || '');
        this.fieldErrors.topic = '';
        this.closeTopicPicker({ restoreFocus: false });
    },
    topicIsValid() {
        return normalizeText(this.form.topic).trim().length >= 3;
    },
    hasSubject() {
        return Boolean(this.form.subject_id || normalizeText(this.form.subject_name).trim());
    },
    canSubmit() {
        return this.hasGrade() && this.hasSubject() && this.topicIsValid() && Boolean(this.form.lang) && Boolean(this.form.theme);
    },
    /**
     * Server-side validation and the allowance both run again on the request; this
     * only spares the teacher a round trip and keeps every entered value.
     */
    firstInvalid() {
        if (!this.hasGrade()) {
            this.fieldErrors.grade = this.labels.gradeRequired || '';

            return 'presentation-other-grade';
        }

        if (!this.hasSubject()) {
            this.fieldErrors.subject = this.labels.subjectRequired || '';

            return 'presentation-subject';
        }

        if (!this.topicIsValid()) {
            this.fieldErrors.topic = this.labels.topicRequired || '';

            return 'presentation-topic';
        }

        return '';
    },

    payload() {
        const body = {
            topic: normalizeText(this.form.topic).trim(),
            level: this.form.level,
            lang: this.form.lang,
            brief: normalizeText(this.form.brief).trim(),
            theme: this.form.theme,
            slide_count: Number(this.form.slide_count),
        };

        if (this.form.grade_id) {
            body.grade_id = Number(this.form.grade_id);
        }
        if (this.form.subject_id) {
            body.subject_id = Number(this.form.subject_id);
        }

        body.grade = String(this.form.grade_label || '');
        body.subject = String(this.form.subject_name || '');

        return body;
    },

    async generate() {
        if (this.busy || this.redirecting) return;

        const invalid = this.firstInvalid();

        if (invalid) {
            const node = document.getElementById(invalid);

            if (node instanceof HTMLElement && node.offsetParent !== null) {
                node.focus();
                node.scrollIntoView({ block: 'center' });
            }

            return;
        }

        if (!this.form.lang) return toast('danger', this.labels.languageRequired);
        if (!this.form.theme) return toast('danger', this.labels.templateRequired);

        this.outcome = null;
        this.busy = true;

        try {
            const accepted = await jsonFetch(this.routes.generate, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify(this.payload()),
            });

            if (accepted.usage) {
                this.usage = accepted.usage;
            }

            this.attemptId = String(accepted.attempt_id || '');

            this.land(await awaitAttempt(accepted, {
                kind: KIND,
                owner: this.owner,
                timeoutMessage: this.labels.aiWaitEnded,
                onWaiting: (message) => { this.waitingMessage = message || this.labels.generationWaiting || ''; },
            }));
        } catch (error) {
            const outcome = (error instanceof TypeError ? '' : error.message) || this.labels.aiFailed || '';

            this.showOutcome(outcome);
        } finally {
            this.waitingMessage = '';
            this.busy = false;
        }
    },
    land(payload) {
        if (payload?.usage) {
            this.usage = payload.usage;
        }

        if (!payload?.view_url) {
            throw new Error(this.labels.redirectMissing);
        }

        this.redirecting = true;
        window.location.assign(payload.view_url);
    },
    async resumePendingAttempt() {
        const pending = pendingAttempt(KIND, this.owner);

        if (!pending || this.gated || this.busy) return;

        this.outcome = null;
        this.attemptId = String(pending.attempt_id || '');
        this.busy = true;

        try {
            this.land(await awaitAttempt(pending, {
                kind: KIND,
                owner: this.owner,
                timeoutMessage: this.labels.aiWaitEnded,
                onWaiting: (message) => { this.waitingMessage = message || this.labels.generationWaiting || ''; },
            }));
        } catch (error) {
            const outcome = (error instanceof TypeError ? '' : error.message) || this.labels.aiFailed || '';

            this.showOutcome(outcome);
        } finally {
            this.waitingMessage = '';
            this.busy = false;
        }
    },
    showOutcome(message) {
        this.outcome = outcomeNotice(message, this.labels.savedTitle, this.routes.savedIndex);

        if (!this.outcome) {
            return;
        }

        this.$nextTick(() => window.requestAnimationFrame(() => {
            const node = this.$refs.outcomeNotice;

            if (!node || node.offsetParent === null) {
                return;
            }

            node.scrollIntoView({ block: 'nearest' });
        }));
    },
});
