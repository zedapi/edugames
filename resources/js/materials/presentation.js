import { jsonFetch, jsonHeaders, normalizeText, outcomeNotice, toast } from './utils';
import { awaitAttempt, pendingAttempt } from './attempt';

const KIND = 'presentation';

window.presentationMaterial = (config = {}) => ({
    owner: String(config.owner || ''),
    routes: config.routes || {},
    labels: config.labels || {},
    catalog: config.catalog || { grades: [], subjects: [], topics: [] },
    quickLanguages: Array.isArray(config.quickLanguages) ? config.quickLanguages : [],
    languages: Array.isArray(config.languages) ? config.languages : [],
    templates: Array.isArray(config.templates) ? config.templates : [],
    usage: config.usage || null,
    gated: Boolean(config.gated),
    busy: false,
    redirecting: false,
    waitingMessage: '',
    outcome: null,
    activeStep: 1,
    topicModalOpen: false,
    languageModalOpen: false,
    topicSearch: '',
    languageSearch: '',
    otherField: '',
    otherGrade: '',
    otherSubject: '',
    previouslyFocusedElement: null,
    fieldErrors: { topic: '' },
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
        this.completeStep(5);
    },

    languageLabel(value) {
        const match = this.languages.find((language) => language.code === value);
        return match?.native || String(value || '').toUpperCase() || '-';
    },
    filteredLanguages() {
        const query = normalizeText(this.languageSearch).toLowerCase().trim();
        if (!query) {
            return this.languages;
        }

        return this.languages.filter((language) => (
            String(language.native || '').toLowerCase().includes(query)
            || String(language.english || '').toLowerCase().includes(query)
            || String(language.code || '').toLowerCase().includes(query)
        ));
    },
    openLanguageModal() {
        if (this.busy || this.redirecting) return;
        this.previouslyFocusedElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        this.languageSearch = '';
        this.languageModalOpen = true;
        this.$nextTick(() => this.$refs.languageSearchInput?.focus());
    },
    closeLanguageModal({ restoreFocus = true } = {}) {
        this.languageModalOpen = false;

        if (restoreFocus && this.previouslyFocusedElement) {
            this.$nextTick(() => this.previouslyFocusedElement?.focus?.());
        }

        this.previouslyFocusedElement = null;
    },
    chooseLanguage(code) {
        if (this.busy || this.redirecting) return;
        this.form.lang = code;
        this.closeLanguageModal({ restoreFocus: false });
        this.completeStep(4);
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
    /**
     * Clones the canonical <x-menu.icon> template rendered in the Blade. Only
     * allowlisted template ids are reachable, so no markup ever comes from data.
     */
    renderSubjectIcon(target, key) {
        if (!(target instanceof HTMLElement)) {
            return;
        }

        const safeKey = String(key || '').replace(/[^a-z0-9_-]/gi, '');
        const template = document.getElementById('subject-icon-' + safeKey)
            || document.getElementById('subject-icon-subject');

        target.replaceChildren();

        if (template instanceof HTMLTemplateElement) {
            target.appendChild(template.content.cloneNode(true));
        }
    },
    chooseGrade(grade) {
        if (this.busy || this.redirecting) return;
        this.otherField = '';
        this.form.grade_id = grade.id;
        this.form.grade_label = grade.label;
        this.form.subject_id = '';
        this.form.subject_name = '';
        this.completeStep(1);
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
    chooseSubject(subject) {
        if (this.busy || this.redirecting) return;
        this.otherField = '';
        this.form.subject_id = subject.id;
        this.form.subject_name = subject.label;
        this.completeStep(2);
    },

    openOther(field) {
        if (this.busy || this.redirecting) return;
        this.otherField = field;
        this.$nextTick(() => this.$refs[field === 'grade' ? 'otherGradeInput' : 'otherSubjectInput']?.focus());
    },
    confirmOther(field) {
        const value = normalizeText(field === 'grade' ? this.otherGrade : this.otherSubject).trim();
        if (!value) return;

        if (field === 'grade') {
            this.form.grade_id = '';
            this.form.grade_label = value;
            this.form.subject_id = '';
            this.form.subject_name = '';
        } else {
            this.form.subject_id = '';
            this.form.subject_name = value;
        }

        this.otherField = '';
        this.completeStep(field === 'grade' ? 1 : 2);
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
        this.completeStep(3);
    },
    confirmTopic() {
        if (!this.topicIsValid()) {
            this.fieldErrors.topic = this.labels.topicRequired || '';
            return;
        }

        this.fieldErrors.topic = '';
        this.completeStep(3);
    },
    topicIsValid() {
        return normalizeText(this.form.topic).trim().length >= 3;
    },

    stepComplete(step) {
        if (step === 1) return Boolean(this.form.grade_id || this.form.grade_label);
        if (step === 2) return Boolean(this.form.subject_id || this.form.subject_name);
        if (step === 3) return this.topicIsValid();
        if (step === 4) return Boolean(this.form.lang);
        if (step === 5) return Boolean(this.form.theme);
        if (step === 6) return Boolean(this.form.slide_count);
        return false;
    },
    stepStatus(step) {
        if (this.stepComplete(step) && this.activeStep > step) return 'complete';
        if (this.activeStep === step) return 'active';
        return this.canOpenStep(step) ? 'ready' : 'locked';
    },
    canOpenStep(step) {
        if (this.busy || this.redirecting) return false;
        if (step === 1) return true;
        for (let current = 1; current < step; current += 1) {
            if (!this.stepComplete(current)) return false;
        }
        return true;
    },
    openStep(step) {
        if (!this.canOpenStep(step)) return;
        this.activeStep = step;
        this.scrollStep(step);
    },
    completeStep(step) {
        if (this.busy || this.redirecting) return;
        this.activeStep = Math.min(6, step + 1);
        this.$nextTick(() => this.scrollStep(this.activeStep));
    },
    scrollStep(step) {
        this.$refs[`step${step}`]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    },
    canSubmit() {
        return [1, 2, 3, 4, 5].every((step) => this.stepComplete(step));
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
        if (!this.topicIsValid()) {
            this.fieldErrors.topic = this.labels.topicRequired || '';
            this.openStep(3);
            return;
        }
        if (!this.stepComplete(1)) return toast('danger', this.labels.gradeRequired);
        if (!this.stepComplete(2)) return toast('danger', this.labels.subjectRequired);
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
