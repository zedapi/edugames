import {
    cleanPdfText,
    jsonFetch,
    jsonHeaders,
    normalizeText,
    safeFilename,
    outcomeNotice,
    toast,
} from './utils';

import { awaitAttempt, pendingAttempt } from './attempt';

import {
    appendPdfFooters,
    createPdfDoc,
    drawPdfCenteredTitle,
    drawPdfSheetFrame,
    ensurePdfSupport,
    setPdfFont,
} from './pdf-helpers';

window.topicMaterial = (config = {}) => ({
    owner: String(config.owner || ''),
    mode: config.mode || 'create',
    routes: config.routes || {},
    labels: config.labels || {},
    catalog: config.catalog || { grades: [], subjects: [], topics: [] },
    languages: Array.isArray(config.languages) ? config.languages : [],
    data: config.savedMaterial?.payload?.data || null,
    saved: config.savedMaterial || null,
    showAnswers: false,
    showAnswersBeforeEdit: false,
    editing: false,
    editSnapshot: '',
    pdfWithAnswers: true,
    pdfBusy: false,
    pdfModalOpen: false,
    busy: false,
    waitingMessage: '',
    outcome: null,
    redirecting: false,
    maxTaskCount: Math.max(1, Number(config.maxTaskCount || 100)),
    taskResponses: {},
    taskStates: {},
    taskCheckTimers: {},
    activeStep: config.savedMaterial ? 6 : 1,
    topicModalOpen: false,
    languageModalOpen: false,
    languageSearch: '',
    previouslyFocusedElement: null,
    topicCreateMode: false,
    topicCreateBusy: false,
    topicSearch: '',
    taskCounts: {
        single_choice: Number(config.savedMaterial?.payload?.data?.config?.task_type_counts?.single_choice ?? 10),
        short_answer: Number(config.savedMaterial?.payload?.data?.config?.task_type_counts?.short_answer ?? 5),
        fill_blank: Number(config.savedMaterial?.payload?.data?.config?.task_type_counts?.fill_blank ?? 5),
    },
    taskTypeMin: { single_choice: 3, short_answer: 0, fill_blank: 0 },
    taskTypeMax: { single_choice: 50, short_answer: 25, fill_blank: 25 },
    defaultTaskCounts: { single_choice: 10, short_answer: 5, fill_blank: 5 },
    topicDraft: {
        name: '',
        quarter: '',
        week: '',
    },
    form: {
        grade_id: config.savedMaterial?.payload?.data?.config?.grade_id || '',
        grade_label: config.savedMaterial?.payload?.data?.config?.grade_label || '',
        subject_id: config.savedMaterial?.payload?.data?.config?.subject_id || '',
        subject_name: config.savedMaterial?.payload?.data?.config?.subject_name || '',
        topic_id: config.savedMaterial?.payload?.data?.config?.topic_id || '',
        topic_name: config.savedMaterial?.payload?.data?.config?.topic_name || '',
        language: config.savedMaterial?.payload?.data?.config?.language || config.defaultLanguage || 'uz',
        difficulty: config.savedMaterial?.payload?.data?.config?.difficulty || 'mixed',
        task_count: Number(config.savedMaterial?.payload?.data?.config?.task_count || 15),
        task_types: config.savedMaterial?.payload?.data?.config?.task_types || ['single_choice', 'short_answer', 'fill_blank'],
    },
    init() {
        if (this.data && !this.form.language) {
            this.form.language = this.data?.config?.language || config.defaultLanguage || 'uz';
        }

        if (this.data) {
            this.setData(this.data);
        }

        this.$watch('showAnswers', (enabled) => {
            if (enabled) {
                this.clearTaskCheckTimers();
            }
        });

        this.resumePendingAttempt();
    },
    setData(data) {
        this.clearTaskInteraction();
        this.data = data ? JSON.parse(JSON.stringify(data)) : null;

        if (!this.data) {
            return;
        }

        this.syncTaskMetadata();
        this.captureEditSnapshot();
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
        this.form.language = code;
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
    chooseDifficulty(value) {
        if (this.busy || this.redirecting) return;
        this.form.difficulty = value;
    },
    difficultyLabel(value) {
        return this.labels.difficulties?.[value] || value || '-';
    },
    difficultyDescription(value) {
        return this.labels.difficultyDescriptions?.[value] || '';
    },
    stepComplete(step) {
        if (step === 1) return Boolean(this.form.grade_id || this.form.grade_label);
        if (step === 2) return Boolean(this.form.subject_id || this.form.subject_name);
        if (step === 3) return Boolean(normalizeText(this.form.topic_name).trim());
        if (step === 4) return Boolean(this.form.language);
        if (step === 5) return this.totalTasks() > 0;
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
        this.activeStep = Math.min(5, step + 1);
        this.$nextTick(() => this.scrollStep(this.activeStep));
    },
    scrollStep(step) {
        this.$refs[`step${step}`]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    },
    chooseGrade(grade) {
        if (this.busy || this.redirecting) return;
        this.form.grade_id = grade.id;
        this.form.grade_label = grade.label;
        this.form.subject_id = '';
        this.form.subject_name = '';
        this.form.topic_id = '';
        this.form.topic_name = '';
        this.topicSearch = '';
        this.topicModalOpen = false;
        this.topicCreateMode = false;
        this.completeStep(1);
    },
    selectedGrade() {
        return this.catalog.grades.find((grade) => Number(grade.id) === Number(this.form.grade_id)) || null;
    },
    catalogSubjectMatchesGrade(subject, gradeId) {
        const normalizedGradeId = Number(gradeId || 0);
        if (!normalizedGradeId) {
            return false;
        }

        // Union semantics, matching the backend: a subject belongs to a grade
        // via the pivot (grade_ids) OR the legacy scalar column (grade_id).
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
    selectedSubject() {
        return this.catalog.subjects.find((subject) => Number(subject.id) === Number(this.form.subject_id)) || null;
    },
    chooseSubject(subject) {
        if (this.busy || this.redirecting) return;
        this.form.subject_id = subject.id;
        this.form.subject_name = subject.label;
        this.form.topic_id = '';
        this.form.topic_name = '';
        this.topicSearch = '';
        this.topicModalOpen = false;
        this.topicCreateMode = false;
        this.completeStep(2);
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
    selectedTopicMeta() {
        const current = this.catalog.topics.find((topic) => Number(topic.id) === Number(this.form.topic_id));
        return this.topicTimeline(current);
    },
    openTopicPicker() {
        if (this.busy || this.redirecting) return;

        if (Number(this.form.grade_id || 0) < 1 || Number(this.form.subject_id || 0) < 1) {
            return;
        }

        this.previouslyFocusedElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        this.topicSearch = normalizeText(this.form.topic_name || '').trim();
        this.topicModalOpen = true;
        this.topicCreateMode = false;
        this.topicDraft = { name: '', quarter: '', week: '' };
        this.$nextTick(() => this.$refs.topicSearchInput?.focus());
    },
    closeTopicModal({ restoreFocus = true } = {}) {
        this.topicModalOpen = false;
        this.topicCreateMode = false;

        if (restoreFocus && this.previouslyFocusedElement) {
            this.$nextTick(() => this.previouslyFocusedElement?.focus?.());
        }

        this.previouslyFocusedElement = null;
    },
    filteredTopics() {
        const subjectId = Number(this.form.subject_id || 0);
        const gradeId = Number(this.form.grade_id || 0);
        const gradeNumber = Number(this.selectedGrade()?.number || 0);
        const query = normalizeText(this.topicSearch).toLowerCase();

        if (!subjectId || !gradeId) {
            return [];
        }

        return this.catalog.topics
            .filter((topic) => Number(topic.subject_id) === subjectId)
            .filter((topic) => {
                const topicGradeId = Number(topic.grade_id || 0);
                const topicGradeNumber = Number(topic.grade_number || 0);

                if (topicGradeId > 0) {
                    return topicGradeId === gradeId;
                }

                if (topicGradeNumber > 0 && gradeNumber > 0) {
                    return topicGradeNumber === gradeNumber;
                }

                return true;
            })
            .filter((topic) => !query || normalizeText(topic.label || '').toLowerCase().includes(query))
            .sort((left, right) => {
                const quarterDiff = Number(left.quarter || 0) - Number(right.quarter || 0);
                if (quarterDiff !== 0) return quarterDiff;
                const weekDiff = Number(left.week || 0) - Number(right.week || 0);
                if (weekDiff !== 0) return weekDiff;
                return String(left.label || '').localeCompare(String(right.label || ''));
            });
    },
    chooseTopic(topic) {
        if (this.busy || this.redirecting) return;
        this.form.topic_id = topic.id || '';
        this.form.topic_name = topic.label || topic.name || '';
        this.topicCreateMode = false;
        this.topicSearch = normalizeText(topic.label || topic.name || '').trim();
        this.closeTopicModal({ restoreFocus: false });
        this.completeStep(3);
    },
    confirmTopicSearch() {
        const match = this.filteredTopics()[0];
        if (match) {
            this.chooseTopic(match);
            return;
        }

        this.openTopicCreate(this.topicSearch);
    },
    openTopicCreate(value = '') {
        if (this.busy || this.redirecting) return;
        this.previouslyFocusedElement = this.previouslyFocusedElement || (document.activeElement instanceof HTMLElement ? document.activeElement : null);
        this.topicModalOpen = true;
        this.topicDraft = {
            name: normalizeText(value || this.topicSearch).trim(),
            quarter: '',
            week: '',
        };
        this.topicCreateMode = true;
        this.$nextTick(() => this.$refs.topicCreateNameInput?.focus());
    },
    cancelTopicCreate() {
        this.topicCreateMode = false;
        this.$nextTick(() => this.$refs.topicSearchInput?.focus());
    },
    canCreateTopic() {
        return Number(this.form.grade_id || 0) > 0
            && Number(this.form.subject_id || 0) > 0
            && normalizeText(this.topicDraft.name).trim() !== '';
    },
    async createTopic() {
        if (this.topicCreateBusy) return;

        const name = normalizeText(this.topicDraft.name).trim();
        if (!name) {
            toast('danger', this.labels.topicNameRequired);
            return;
        }

        this.topicCreateBusy = true;
        try {
            const payload = await jsonFetch(this.routes.storeTopic, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({
                    grade_id: this.form.grade_id,
                    subject_id: this.form.subject_id,
                    name,
                    quarter: this.topicDraft.quarter || null,
                    week: this.topicDraft.week || null,
                    locale: this.form.language || config.defaultLanguage || 'uz',
                }),
            });

            const existingIndex = this.catalog.topics.findIndex((topic) => Number(topic.id) === Number(payload.data?.id));
            if (existingIndex >= 0) {
                this.catalog.topics.splice(existingIndex, 1, payload.data);
            } else {
                this.catalog.topics.push(payload.data);
            }

            this.chooseTopic(payload.data);
            toast('success', payload.message);
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.topicCreateBusy = false;
        }
    },
    syncGrade() {
        const grade = this.catalog.grades.find((item) => Number(item.id) === Number(this.form.grade_id));
        this.form.grade_label = grade?.label || this.form.grade_label || '';
    },
    syncSubject() {
        const subject = this.catalog.subjects.find((item) => Number(item.id) === Number(this.form.subject_id));
        this.form.subject_name = subject?.label || this.form.subject_name || '';
    },
    totalTasks() {
        return Object.values(this.taskCounts).reduce((sum, count) => sum + Number(count || 0), 0);
    },
    remainingTaskSlots() {
        return Math.max(0, this.maxTaskCount - this.totalTasks());
    },
    taskTypeMaxFor(type) {
        return Number(this.taskTypeMax[type] ?? this.maxTaskCount);
    },
    taskTypeMinFor(type) {
        return Number(this.taskTypeMin[type] ?? 0);
    },
    canIncreaseTaskCount(type) {
        return Number(this.taskCounts[type] || 0) < this.taskTypeMaxFor(type)
            && this.totalTasks() < this.maxTaskCount;
    },
    canDecreaseTaskCount(type) {
        return Number(this.taskCounts[type] || 0) > this.taskTypeMinFor(type);
    },
    changeTaskCount(type, delta) {
        if (this.busy || this.redirecting) return;

        const current = Number(this.taskCounts[type] || 0);

        if (delta > 0 && !this.canIncreaseTaskCount(type)) {
            return;
        }

        if (delta < 0 && !this.canDecreaseTaskCount(type)) {
            return;
        }

        const next = delta > 0
            ? Math.min(this.taskTypeMaxFor(type), current + 1, current + this.remainingTaskSlots())
            : Math.max(this.taskTypeMinFor(type), current - 1);

        this.taskCounts[type] = next;
        this.form.task_count = this.totalTasks();
    },
    resetTaskCounts() {
        if (this.busy || this.redirecting) return;

        this.taskCounts = { ...this.defaultTaskCounts };
        this.form.task_count = this.totalTasks();
    },
    selectedTaskTypes() {
        return Object.entries(this.taskCounts)
            .filter(([, count]) => Number(count || 0) > 0)
            .map(([type]) => type);
    },
    topicSignature() {
        return JSON.stringify(this.data || null);
    },
    captureEditSnapshot() {
        this.editSnapshot = this.topicSignature();
    },
    editingChanged() {
        return this.editing && this.topicSignature() !== this.editSnapshot;
    },
    toggleEdit() {
        if (!this.data) return;

        if (this.editing) {
            this.cancelEdit();
            return;
        }

        this.syncTaskMetadata();
        this.showAnswersBeforeEdit = this.showAnswers;
        this.showAnswers = false;
        this.clearTaskInteraction();
        this.captureEditSnapshot();
        this.editing = true;
    },
    cancelEdit() {
        if (!this.editing) return;

        if (this.editSnapshot) {
            this.data = JSON.parse(this.editSnapshot);
        }

        this.editing = false;
        this.showAnswers = this.showAnswersBeforeEdit;
        this.clearTaskInteraction();
        this.syncTaskMetadata();
    },
    setEditableTopicTitle(value) {
        const title = String(value || '').trimStart();

        if (!this.data) return;

        this.data.metadata ||= {};
        this.data.config ||= {};
        this.data.metadata.topic = title;
        this.data.config.topic_name = title;
        this.form.topic_name = title;
    },
    taskKey(index) {
        return String(index);
    },
    clearTaskCheckTimers() {
        Object.values(this.taskCheckTimers).forEach((timerId) => window.clearTimeout(timerId));
        this.taskCheckTimers = {};
    },
    clearTaskInteraction() {
        this.clearTaskCheckTimers();
        this.taskResponses = {};
        this.taskStates = {};
    },
    taskResponseValue(index) {
        return this.taskResponses[this.taskKey(index)] || '';
    },
    normalizeTaskFreeText(value) {
        return normalizeText(value)
            .toLowerCase()
            .replace(/[.,!?;:()"`']/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    },
    normalizeTaskInputValue(task, value) {
        if (task?.type === 'single_choice') {
            return this.normalizeOptionValue(value).slice(0, 180);
        }

        return normalizeText(value).replace(/\s+/g, ' ').trimStart().slice(0, 240);
    },
    shouldCheckTask(task, value, force = false) {
        if (!value) {
            return false;
        }

        if (task?.type === 'single_choice' || force) {
            return true;
        }

        return this.normalizeTaskFreeText(value).length >= 2;
    },
    updateTaskResponse(task, index, event) {
        if (this.editing || this.showAnswers) {
            return;
        }

        const key = this.taskKey(index);
        const value = this.normalizeTaskInputValue(task, event.target.value);

        if (!value) {
            delete this.taskResponses[key];
            delete this.taskStates[key];
            event.target.value = '';
            return;
        }

        this.taskResponses[key] = value;
        this.taskStates[key] = this.shouldCheckTask(task, value) ? 'checking' : 'typing';
        event.target.value = value;
        this.queueTaskCheck(task, index);
    },
    handleTaskBlur(task, index) {
        if (this.editing || this.showAnswers) {
            return;
        }

        const key = this.taskKey(index);
        const value = this.taskResponseValue(index);

        if (!value) {
            delete this.taskStates[key];
            return;
        }

        this.queueTaskCheck(task, index, { force: true });
    },
    queueTaskCheck(task, index, { force = false } = {}) {
        const key = this.taskKey(index);
        const value = this.taskResponseValue(index);

        window.clearTimeout(this.taskCheckTimers[key]);
        delete this.taskCheckTimers[key];

        if (!value) {
            delete this.taskStates[key];
            return;
        }

        if (!this.shouldCheckTask(task, value, force)) {
            this.taskStates[key] = 'typing';
            return;
        }

        this.taskStates[key] = 'checking';
        this.taskCheckTimers[key] = window.setTimeout(() => {
            delete this.taskCheckTimers[key];
            this.evaluateTaskResponse(task, index, { force });
        }, force ? 0 : 280);
    },
    evaluateTaskResponse(task, index, { force = false } = {}) {
        const key = this.taskKey(index);
        const value = this.taskResponseValue(index);

        if (!value || !this.taskHasAnswer(task)) {
            delete this.taskStates[key];
            return;
        }

        if (!this.shouldCheckTask(task, value, force)) {
            this.taskStates[key] = 'typing';
            return;
        }

        if (task?.type === 'single_choice') {
            this.taskStates[key] = this.answerMatchesOption(task, value) ? 'correct' : 'incorrect';
            return;
        }

        const answer = this.normalizeTaskFreeText(task?.answer || '');
        const response = this.normalizeTaskFreeText(value);
        this.taskStates[key] = response === answer ? 'correct' : 'incorrect';
    },
    selectTaskOption(task, index, option) {
        if (this.editing || this.showAnswers) {
            return;
        }

        const key = this.taskKey(index);
        this.taskResponses[key] = this.normalizeTaskInputValue(task, option);
        this.taskStates[key] = 'checking';
        this.queueTaskCheck(task, index, { force: true });
    },
    taskOptionSelected(index, option) {
        return this.normalizeOptionValue(this.taskResponseValue(index)).toLowerCase() === this.normalizeOptionValue(option).toLowerCase();
    },
    taskCountLabel() {
        const count = Number(this.data?.tasks?.length || 0);
        const forms = this.labels.tasksWithCount || {};
        let category = count === 1 ? 'one' : 'other';

        try {
            category = new Intl.PluralRules(document.documentElement.lang || 'en').select(count);
        } catch (error) {
            category = count === 1 ? 'one' : 'other';
        }

        return String(forms[category] || forms.other || '').replace(':count', String(count));
    },
    taskHasAnswer(task) {
        if (task?.type === 'single_choice') {
            return normalizeText(task?.answer || '').trim() !== '';
        }

        return this.normalizeTaskFreeText(task?.answer || '') !== '';
    },
    taskOptionClass(task, index, option) {
        const badge = this.taskOptionBadge(task, index, option);

        return {
            'topic-task-option--selected': !badge && this.taskOptionSelected(index, option),
            'topic-task-option--correct': badge === 'correct',
            'topic-task-option--incorrect': badge === 'wrong',
        };
    },
    taskOptionBadge(task, index, option) {
        if (this.editing || !this.taskHasAnswer(task)) {
            return '';
        }

        const selected = this.taskOptionSelected(index, option);

        if (this.showAnswers) {
            if (this.answerMatchesOption(task, option)) {
                return 'correct';
            }

            return selected ? 'wrong' : '';
        }

        if (!selected) {
            return '';
        }

        const state = this.taskStates[this.taskKey(index)] || '';

        if (state === 'correct') {
            return 'correct';
        }

        return state === 'incorrect' ? 'wrong' : '';
    },
    taskVerdict(index) {
        const state = this.taskStates[this.taskKey(index)] || '';

        if (state === 'correct' || state === 'incorrect') {
            return state;
        }

        return '';
    },
    taskFeedback(index) {
        const state = this.taskStates[this.taskKey(index)] || '';

        if (state === 'checking') return this.labels.checking;
        if (state === 'correct') return this.labels.correct;
        if (state === 'incorrect') return this.labels.incorrect;

        return '';
    },
    taskFeedbackClass(index) {
        const state = this.taskStates[this.taskKey(index)] || '';

        return {
            'is-checking': state === 'checking',
            'is-correct': state === 'correct',
            'is-incorrect': state === 'incorrect',
        };
    },
    normalizeOptionValue(value) {
        return normalizeText(value).replace(/\s+/g, ' ').trim();
    },
    syncTaskMetadata() {
        if (!this.data) return;

        this.data.config ||= {};
        this.data.metadata ||= {};
        this.data.tasks = Array.isArray(this.data.tasks) ? this.data.tasks : [];
        this.data.tasks = this.data.tasks
            .map((task, index) => ({
                ...task,
                number: index + 1,
                prompt: normalizeText(task?.prompt || '').replace(/\s+/g, ' ').trim(),
                answer: normalizeText(task?.answer || '').replace(/\s+/g, ' ').trim(),
                options: Array.isArray(task?.options)
                    ? task.options.map((option) => this.normalizeOptionValue(option)).filter((option) => option !== '')
                    : [],
            }))
            .filter((task) => task.prompt !== '');

        const topicTitle = normalizeText(this.data.metadata?.topic || this.data.config?.topic_name || this.form.topic_name || '').replace(/\s+/g, ' ').trim();

        this.data.metadata.topic = topicTitle;
        this.data.metadata.taskCount = this.data.tasks.length;
        this.data.config.topic_name = topicTitle;
        this.data.config.task_count = this.data.tasks.length;
        this.data.config.task_types = this.data.tasks.map((task) => task.type);
        this.data.config.task_type_counts = this.data.tasks.reduce((counts, task) => {
            counts[task.type] = Number(counts[task.type] || 0) + 1;
            return counts;
        }, {});

        this.form.topic_name = topicTitle;
        this.taskCounts = {
            single_choice: Number(this.data.config.task_type_counts.single_choice || 0),
            short_answer: Number(this.data.config.task_type_counts.short_answer || 0),
            fill_blank: Number(this.data.config.task_type_counts.fill_blank || 0),
        };
    },
    async persist(redirect = false, { toastOnSuccess = true } = {}) {
        this.syncTaskMetadata();

        const payload = await jsonFetch(this.routes.save, {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                item_type: 'topic',
                saved_uuid: this.saved?.uuid || null,
                title: this.data.metadata?.topic || this.form.topic_name,
                payload: { version: 1, data: this.data },
            }),
        });

        this.saved = payload.data;

        if (toastOnSuccess) toast('success', payload.message);
        if (redirect && payload.view_url) window.location.assign(payload.view_url);

        return payload;
    },
    async generate(redirect = false) {
        if (this.busy || this.redirecting) return;
        if (!normalizeText(this.form.topic_name).trim()) return toast('danger', this.labels.topicRequired);
        if (!this.form.language) return toast('danger', this.labels.languageRequired);

        this.syncGrade();
        this.syncSubject();
        this.form.task_count = this.totalTasks();
        this.form.task_types = this.selectedTaskTypes();

        if (this.form.task_count < 1) return toast('danger', this.labels.taskRequired);

        this.outcome = null;
        this.busy = true;
        try {
            const payload = await jsonFetch(this.routes.generate, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({ ...this.form, task_type_counts: this.taskCounts, save_generated: Boolean(redirect || this.mode === 'create') }),
            });

            // A 202 carries no material: the status endpoint does, once the job has paid
            // for it. jsonFetch discards the status code, so the body says which it is.
            this.applyGenerated(payload.status === 'queued'
                ? await awaitAttempt(payload, {
                    kind: 'topic',
                    owner: this.owner,
                    timeoutMessage: this.labels.aiWaitEnded,
                    onWaiting: (message) => { this.waitingMessage = message || this.labels.generationWaiting || ''; },
                })
                : payload, redirect);
        } catch (error) {
            const outcome = (error instanceof TypeError ? '' : error.message) || this.labels.aiFailed || '';

            this.showOutcome(outcome);
        } finally {
            this.waitingMessage = '';
            this.busy = false;
        }
    },
    applyGenerated(payload, redirect = false) {
        if (redirect || this.mode === 'create') {
            if (!payload.view_url) {
                throw new Error(this.labels.redirectMissing);
            }

            this.redirecting = true;
            window.location.assign(payload.view_url);
            return;
        }

        this.setData(payload.data);
        if (payload.saved) this.saved = payload.saved;
        toast('success', payload.message);
    },
    showOutcome(message) {
        this.outcome = outcomeNotice(message, this.labels.savedTitle, this.routes.savedIndex);

        if (!this.outcome) {
            return;
        }

        // She may have scrolled far down the wizard during a wait that runs for minutes, and
        // the notice sits at the top of the page: unseen is the same as never stated.
        // Scrolled, never focused: the region is `aria-live`, so it announces itself, while
        // moving focus here stole keystrokes from whatever she was typing. `scroll-margin-top`
        // on the notice is what keeps it clear of the sticky header.
        this.$nextTick(() => window.requestAnimationFrame(() => {
            const node = this.$refs.outcomeNotice;

            if (!node || node.offsetParent === null) {
                return;
            }

            node.scrollIntoView({ block: 'nearest' });
        }));
    },
    async resumePendingAttempt() {
        const pending = pendingAttempt('topic', this.owner);

        if (!pending || this.mode !== 'create' || this.busy) return;

        this.outcome = null;
        this.busy = true;

        try {
            this.applyGenerated(await awaitAttempt(pending, {
                kind: 'topic',
                owner: this.owner,
                timeoutMessage: this.labels.aiWaitEnded,
                onWaiting: (message) => { this.waitingMessage = message || this.labels.generationWaiting || ''; },
            }), true);
        } catch (error) {
            const outcome = (error instanceof TypeError ? '' : error.message) || this.labels.aiFailed || '';

            this.showOutcome(outcome);
        } finally {
            this.waitingMessage = '';
            this.busy = false;
        }
    },
    async save(redirect = false) {
        if (!this.data || this.busy) return;
        this.busy = true;
        try {
            await this.persist(redirect);
            this.captureEditSnapshot();
            this.clearTaskInteraction();
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.busy = false;
        }
    },
    async applyEdits() {
        if (!this.editing || !this.data || this.busy) return;

        this.busy = true;
        try {
            await this.persist(false);
            this.captureEditSnapshot();
            this.editing = false;
            this.showAnswers = this.showAnswersBeforeEdit;
            this.clearTaskInteraction();
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.busy = false;
        }
    },
    async destroy() {
        if (this.busy) return;
        if (!this.saved?.uuid || !confirm(this.labels.confirmDelete)) return;
        await jsonFetch(this.routes.destroy.replace('__UUID__', this.saved.uuid), {
            method: 'DELETE',
            headers: jsonHeaders(),
        });
        window.location.assign(this.routes.savedIndex);
    },
    removeTask(index) {
        if (!this.editing) {
            return;
        }

        this.data.tasks.splice(index, 1);
        this.syncTaskMetadata();
    },
    answerMatchesOption(task, option) {
        const normalizedOption = normalizeText(option).trim().toLowerCase();
        const normalizedAnswer = normalizeText(task?.answer || '').trim().toLowerCase();

        if (!normalizedOption || !normalizedAnswer) return false;
        if (normalizedOption === normalizedAnswer) return true;

        const letterMatch = normalizedAnswer.match(/^([a-d])(?:[\).\s:-]|$)/);
        if (!letterMatch) return false;

        const index = (task.options || []).findIndex((item) => normalizeText(item).trim().toLowerCase() === normalizedOption);

        return index === ['a', 'b', 'c', 'd'].indexOf(letterMatch[1]);
    },
    stripOptionLabel(option) {
        return cleanPdfText(option, '').replace(/^\s*[A-F][\).\s:-]+/i, '').trim();
    },
    answerKeyValue(task) {
        if (!task) {
            return '-';
        }

        if (task.type === 'single_choice') {
            const options = (task.options || []).map((option) => this.stripOptionLabel(option));
            const answerText = this.stripOptionLabel(task.answer);
            const optionIndex = options.findIndex((option) => normalizeText(option).trim().toLowerCase() === normalizeText(answerText).trim().toLowerCase());

            if (optionIndex >= 0) {
                return String.fromCharCode(65 + optionIndex);
            }

            const letterMatch = normalizeText(task.answer || '').trim().match(/^([a-f])(?:[\).\s:-]|$)/i);
            if (letterMatch) {
                return letterMatch[1].toUpperCase();
            }
        }

        return cleanPdfText(task.answer, '-');
    },
    openPdfModal() {
        if (!this.data || this.busy || this.pdfBusy) return;
        this.pdfModalOpen = true;
    },
    closePdfModal() {
        if (this.pdfBusy) return;
        this.pdfModalOpen = false;
    },
    async downloadPdf() {
        if (!this.data || this.pdfBusy) return;

        this.pdfModalOpen = false;
        this.pdfBusy = true;

        try {
            await ensurePdfSupport();
            await new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
            const doc = await createPdfDoc({ orientation: 'portrait', unit: 'mm', format: 'a4' });
            this.drawPdf(doc, Boolean(this.pdfWithAnswers));
            doc.save(`EduGames-topic-${safeFilename(this.data.metadata?.topic, 'topic')}.pdf`);
        } catch (error) {
            toast('danger', error.message || 'PDF export failed');
        } finally {
            this.pdfBusy = false;
        }
    },
    drawPdf(doc, answers) {
        const tasks = this.data.tasks || [];
        let pageWidth = doc.internal.pageSize.getWidth();
        let pageHeight = doc.internal.pageSize.getHeight();
        const margin = 16;
        const maxWidth = pageWidth - margin * 2;
        const promptFontSize = 14;
        const optionFontSize = 12.5;
        const ruleFontSize = 11;
        const questionLineHeight = promptFontSize * 0.4545;
        const footerHeight = 14;
        // A rule shares the prompt's line only when this much writing room is left, so a
        // question ending near the margin never gets a stub nobody can write on.
        const minInlineRuleWidth = 45;
        const inlineRuleGap = 4;
        const title = cleanPdfText(this.data.metadata?.topic, this.labels.topic);
        const subjectName = cleanPdfText(this.data.config?.subject_name || this.data.metadata?.subject, '');
        const gradeLabel = cleanPdfText(this.data.config?.grade_label || this.data.metadata?.grade, '');
        const infoLine = [subjectName, gradeLabel].filter(Boolean).join(' - ');

        // A pupil writes their name once: the name/grade/score row belongs to the first
        // page, and a continuation page carries only what identifies the sheet.
        const drawHeader = (variant = 'first') => {
            drawPdfSheetFrame(doc, pageWidth, pageHeight, { margin });
            setPdfFont(doc, 'bold');
            const titleLayout = drawPdfCenteredTitle(doc, title, pageWidth / 2, 16, maxWidth, {
                maxFont: 16,
                minFont: 12,
                maxLines: 3,
                fallback: this.labels.topic,
            });
            setPdfFont(doc, 'normal');
            doc.setFontSize(10.5);
            doc.setTextColor(80, 80, 80);
            const infoY = titleLayout.endY + 5;
            doc.text(infoLine || `${tasks.length} ${this.labels.tasks}`, pageWidth / 2, infoY, { align: 'center' });
            doc.setTextColor(0, 0, 0);

            if (variant === 'continuation') {
                return infoY + 7;
            }

            const fieldsY = infoY + 7;
            doc.text(`${this.labels.studentName}: ___________________`, margin, fieldsY);
            doc.text(`${this.labels.grade}: __________`, margin + 70, fieldsY);
            doc.text(`${this.labels.score}: __________`, pageWidth - margin - 30, fieldsY);
            return fieldsY + 7;
        };

        let y = drawHeader('first');
        const contentTop = y;

        // One break decision per question, taken against the whole item, so a prompt is
        // never split from the options or the writing line that answer it.
        const breakForHeight = (height) => {
            if (y > contentTop && y + height > pageHeight - footerHeight) {
                doc.addPage();
                pageWidth = doc.internal.pageSize.getWidth();
                pageHeight = doc.internal.pageSize.getHeight();
                y = drawHeader('continuation');
            }
        };

        const pickOptionLayout = (options) => {
            const columnCounts = [4, 2, 1];
            setPdfFont(doc, 'normal');
            doc.setFontSize(optionFontSize);

            for (const columns of columnCounts) {
                const gap = 6;
                const columnWidth = (maxWidth - gap * (columns - 1)) / columns;
                const fits = options.every((option, index) => {
                    const label = String.fromCharCode(65 + index);
                    return doc.getTextWidth(`${label}) ${option}`) <= columnWidth;
                });

                if (fits) {
                    return { columns, gap, columnWidth, fontSize: optionFontSize };
                }
            }

            return {
                columns: 1,
                gap: 6,
                columnWidth: maxWidth,
                fontSize: optionFontSize,
            };
        };

        const measureOptions = (cleaned) => {
            const layout = pickOptionLayout(cleaned);
            const lineHeight = Math.max(4, layout.fontSize * 0.45 + 1.5);
            setPdfFont(doc, 'normal');
            doc.setFontSize(layout.fontSize);
            const rows = [];
            let height = 0;

            for (let row = 0; row < Math.ceil(cleaned.length / layout.columns); row += 1) {
                let maxLines = 1;
                const cells = [];

                for (let column = 0; column < layout.columns; column += 1) {
                    const index = row * layout.columns + column;
                    if (index >= cleaned.length) {
                        continue;
                    }

                    const label = String.fromCharCode(65 + index);
                    const lines = doc.splitTextToSize(`${label}) ${cleaned[index]}`, layout.columnWidth - 2);
                    maxLines = Math.max(maxLines, lines.length);
                    cells.push({ column, lines });
                }

                rows.push({ cells, maxLines });
                height += maxLines * lineHeight + 1;
            }

            return { layout, lineHeight, rows, height };
        };

        const measureItem = (task, index) => {
            const prompt = cleanPdfText(task.prompt, this.labels.topic);
            setPdfFont(doc, 'normal');
            doc.setFontSize(promptFontSize);
            const promptLines = doc.splitTextToSize(`${index + 1}. ${prompt}`, maxWidth);
            const promptHeight = promptLines.length * questionLineHeight + 2;
            const cleaned = (task.options || []).map((option) => this.stripOptionLabel(option)).filter(Boolean);

            // The presence of options decides the response control, the same predicate the
            // screen uses; every other task — short_answer, fill_blank, and a choice task
            // whose options were all stripped empty — gets a writing rule.
            if (cleaned.length) {
                const options = measureOptions(cleaned);

                return { promptLines, options, rule: null, height: promptHeight + options.height + 1 };
            }

            setPdfFont(doc, 'normal');
            doc.setFontSize(promptFontSize);
            const lastLineWidth = doc.getTextWidth(promptLines[promptLines.length - 1] || '');
            const inlineRoom = maxWidth - lastLineWidth - inlineRuleGap;
            const inline = inlineRoom >= minInlineRuleWidth;

            return {
                promptLines,
                options: null,
                rule: {
                    inline,
                    x: inline ? margin + lastLineWidth + inlineRuleGap : margin + 4,
                    width: inline ? inlineRoom : maxWidth - 4,
                },
                height: inline ? promptHeight : promptHeight + questionLineHeight + 1,
            };
        };

        const drawItem = (item) => {
            setPdfFont(doc, 'normal');
            doc.setFontSize(promptFontSize);
            doc.text(item.promptLines, margin, y);
            const lastBaseline = y + (item.promptLines.length - 1) * questionLineHeight;
            y += item.promptLines.length * questionLineHeight + 2;

            if (item.options) {
                doc.setFontSize(item.options.layout.fontSize);
                item.options.rows.forEach((row) => {
                    row.cells.forEach((cell) => {
                        const x = margin + cell.column * (item.options.layout.columnWidth + item.options.layout.gap);
                        doc.text(cell.lines, x, y);
                    });
                    y += row.maxLines * item.options.lineHeight + 1;
                });
                y += 1;

                return;
            }

            doc.setFontSize(ruleFontSize);
            const unitWidth = doc.getTextWidth('_') || 1.6;
            const count = Math.max(4, Math.floor(item.rule.width / unitWidth));
            doc.text('_'.repeat(count), item.rule.x, item.rule.inline ? lastBaseline : y);

            if (!item.rule.inline) {
                y += questionLineHeight + 1;
            }
        };

        tasks.forEach((task, index) => {
            const item = measureItem(task, index);
            breakForHeight(item.height);
            drawItem(item);
        });

        if (answers && tasks.length) {
            const drawAnswersHeader = () => {
                drawPdfSheetFrame(doc, pageWidth, pageHeight, { margin });
                setPdfFont(doc, 'bold');
                const titleLayout = drawPdfCenteredTitle(doc, `${this.labels.answerKey} - ${title}`, pageWidth / 2, 17, maxWidth, {
                    maxFont: 14,
                    minFont: 11,
                    maxLines: 3,
                    fallback: this.labels.answerKey,
                });
                setPdfFont(doc, 'normal');
                doc.setFontSize(10);
                doc.setTextColor(80, 80, 80);
                const subtitleY = titleLayout.endY + 7;
                doc.text(this.labels.answerList, pageWidth / 2, subtitleY, { align: 'center' });
                doc.setTextColor(0, 0, 0);
                return subtitleY + 8;
            };

            doc.addPage();
            pageWidth = doc.internal.pageSize.getWidth();
            pageHeight = doc.internal.pageSize.getHeight();
            let answerY = drawAnswersHeader();
            const columnGap = 8;
            const columnCount = 2;
            const columnWidth = (pageWidth - margin * 2 - columnGap) / columnCount;
            const answerLineHeight = 5.5;
            const rowGap = 3;
            const answersList = tasks.map((task, index) => ({
                number: index + 1,
                value: this.answerKeyValue(task),
            }));

            const splitIndex = Math.ceil(answersList.length / 2);
            const leftAnswers = answersList.slice(0, splitIndex);
            const rightAnswers = answersList.slice(splitIndex);
            const totalRows = Math.max(leftAnswers.length, rightAnswers.length);

            for (let row = 0; row < totalRows; row += 1) {
                const left = leftAnswers[row];
                const right = rightAnswers[row];
                const leftLines = left ? doc.splitTextToSize(cleanPdfText(left.value, '-'), columnWidth - 20) : [];
                const rightLines = right ? doc.splitTextToSize(cleanPdfText(right.value, '-'), columnWidth - 20) : [];
                const rowHeight = Math.max(leftLines.length, rightLines.length, 1) * answerLineHeight;

                if (answerY + rowHeight + rowGap > pageHeight - footerHeight) {
                    doc.addPage();
                    pageWidth = doc.internal.pageSize.getWidth();
                    pageHeight = doc.internal.pageSize.getHeight();
                    answerY = drawAnswersHeader();
                }

                setPdfFont(doc, 'normal');
                doc.setFontSize(ruleFontSize);

                if (left) {
                    doc.text(`${left.number}.`, margin + 4, answerY + 6);
                    doc.text(leftLines, margin + 14, answerY + 6);
                }

                if (right) {
                    const x = margin + columnWidth + columnGap;
                    doc.text(`${right.number}.`, x + 4, answerY + 6);
                    doc.text(rightLines, x + 14, answerY + 6);
                }

                answerY += rowHeight + rowGap;
            }
        }

        appendPdfFooters(doc, this.labels.footer, { margin, showPageNumbers: true });
    },
    print() {
        window.print();
    },
});
