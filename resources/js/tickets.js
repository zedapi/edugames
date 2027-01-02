import '../css/guest-gate.css';
/**
 * Tickets game — Alpine component factories (builder + play).
 *
 * Registered as globals (mirrors `window.gameHubSetCard` in app.js) so the
 * blades can reference them directly from `x-data` before Alpine.start() runs.
 * Loaded only on the tickets create/edit/play pages via @vite.
 */

import '../css/tickets.css';
import './lib/render-rich.js';
import { pruneNamespacedKeys, stampedPayload } from './lib/game-storage.js';
import { goHomeOrBack } from './lib/home-nav.js';
import { trapDialogFocus } from './lib/modal-focus.js';
import { bindPressFeedback } from './lib/press-feedback.js';
import { createResultWindow } from './lib/result-window.js';
import { createSettingsCard } from './lib/settings-card.js';
import './lib/play-record.js';
import { mergeServerErrors, notifyBuilderError, preventImplicitSubmit, revealBuilderError, serverErrorEntries, sortBuilderErrors } from './lib/builder-error-reveal.js';
import { keepTypedPage } from './lib/typed-page.js';
import './game-background/index.js';

let uidCounter = 0;
const nextUid = () => `tk-${++uidCounter}`;

const ZOOM_KEY = 'edugames:tickets:zoom';
const ZOOM_MIN = 70;
const ZOOM_MAX = 140;

const clampZoom = (value) => Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, Math.round(value)));

const storedZoom = () => {
    try {
        const saved = Number.parseInt(String(localStorage.getItem(ZOOM_KEY) ?? ''), 10);

        return Number.isNaN(saved) ? 100 : clampZoom(saved);
    } catch (error) {
        return 100;
    }
};

// Ticket colour is a hash of the stable ticket number, never Math.random(), so a
// ticket keeps its palette across re-render, reset and reload.
const TICKET_TONE_COUNT = 8;

const ticketTone = (number) => {
    const value = Math.abs(parseInt(number, 10) || 0);

    return ((value * 2654435761) >>> 0) % TICKET_TONE_COUNT;
};

/* ── Builder (create / edit) ─────────────────────────────────────────────── */
const normalizeLanguage = (value, codes) => {
    const code = String(value ?? '').trim().toLowerCase().replace('_', '-').split('-')[0];

    return Array.isArray(codes) && codes.length > 0 && !codes.includes(code) ? '' : code;
};

window.ticketsBuilder = (boot = {}, extras = {}) => ({
    minQuestions: Math.max(1, Number(extras.minQuestions) || 5),
    maxQuestionsPerTicket: Math.max(1, Number(boot.maxQuestionsPerTicket) || 5),
    maxTickets: Math.max(1, Number(boot.maxTickets) || 60),
    maxQuestions: Math.max(1, Number(boot.maxQuestions) || 100),
    tickets: [],
    title: String(boot.title || ''),
    description: String(boot.description || ''),
    selectedGrades: (boot.selectedGrades || []).map(String),
    gradeOther: String(boot.gradeOther || '').trim(),
    gradeOtherOpen: false,
    gradeOtherDraft: '',
    subjectId: String(boot.subjectId || ''),
    subjects: Array.isArray(boot.subjects) ? boot.subjects : [],
    visibility: boot.visibility === 'private' ? 'private' : 'public',
    coverName: String(boot.coverName || ''),
    coverPreview: String(boot.coverPreview || ''),
    removeCover: boot.removeCover === true,
    coverUploadUrl: String(boot.coverUploadUrl || ''),
    coverMediaUuid: String(boot.coverMediaUuid || ''),
    coverServedPreview: String(boot.coverPreview || ''),
    coverUpload: null,
    submitting: false,
    imageUploadUrl: String(boot.imageUploadUrl || ''),
    mediaStateUrlTemplate: String(boot.mediaStateUrlTemplate || ''),
    imageMaxKb: Math.max(1, Number(boot.imageMaxKb) || 2048),
    labels: { ...(boot.labels || {}), ...(extras.labels || {}) },
    language: normalizeLanguage(boot.language, extras.languageCodes),
    submissionAttempted: false,
    revealedKey: '',
    serverErrors: [],

    init() {
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.submitting = false;
            }
        });
        const seed = Array.isArray(boot.questions) && boot.questions.length ? boot.questions : null;
        if (seed) {
            this.hydrate(seed);
        } else {
            this.tickets = [this.makeTicket()];
        }
        keepTypedPage({
            root: this.$root,
            read: () => this.typedState(),
            write: (state, options) => this.writeTypedState(state, options),
            essence: (state) => this.typedEssence(state),
            sending: () => this.submitting,
        });
        this.initServerErrors(extras.serverErrors);
    },

    typedState() {
        return {
            title: this.title,
            description: this.description,
            language: this.language,
            visibility: this.visibility,
            selectedGrades: [...this.selectedGrades],
            gradeOther: this.gradeOther,
            subjectId: this.subjectId,
            removeCover: this.removeCover,
            cover: this.coverMediaUuid === '' ? null : { uuid: this.coverMediaUuid, name: this.coverName, preview: this.coverServedPreview },
            questions: this.tickets.flatMap((ticket, index) => ticket.questions.map((question) => ({
                ticket: index + 1,
                persistedId: question.persistedId,
                question: question.question,
                answer: question.answer,
                temp_image_uuid: question.tempMediaUuid,
                remove_image: question.removeImage,
                imagePreviewUrl: question.tempMediaUuid === '' ? '' : question.imageUrl,
                imageName: question.tempMediaUuid === '' ? '' : question.imageName,
            }))),
        };
    },

    writeTypedState(state, { spent }) {
        const { questions, cover, ...fields } = state;
        const stored = new Map(this.tickets.flatMap((ticket) => ticket.questions).map((question) => [question.persistedId, question]));

        Object.assign(this, fields);

        if (cover && !spent) {
            this.coverMediaUuid = cover.uuid;
            this.coverName = cover.name;
            this.coverPreview = cover.preview;
            this.coverServedPreview = cover.preview;
        } else if (state.removeCover) {
            this.coverName = '';
            this.coverPreview = '';
        }

        this.hydrate(questions.map((row) => {
            const saved = row.persistedId === '' ? null : stored.get(row.persistedId);
            const picture = {
                existing_media_uuid: saved?.existingMediaUuid,
                existingImagePreviewUrl: saved?.existingImageUrl,
                existingImageName: saved?.existingImageName,
            };

            return row.temp_image_uuid !== '' && !spent ? { ...row, ...picture } : {
                ...row,
                ...picture,
                temp_image_uuid: '',
                imagePreviewUrl: row.remove_image ? '' : saved?.existingImageUrl,
                imageName: row.remove_image ? '' : saved?.existingImageName,
            };
        }));
    },

    typedEssence(state) {
        return [
            state.title, state.description, state.language, state.visibility, [...state.selectedGrades].sort(), state.gradeOther, state.subjectId,
            state.questions.filter((row) => this.isComplete(row)).map((row) => [row.ticket, row.question, row.answer]),
        ];
    },

    makeQuestion(data = {}) {
        return {
            uid: nextUid(),
            persistedId: String(data.persistedId || ''),
            question: String(data.question || ''),
            answer: String(data.answer || ''),
            imageUrl: String(data.imagePreviewUrl || ''),
            imageName: String(data.imageName || ''),
            // The saved picture's own preview, kept apart from the slot's current one so a refused
            // replacement can fall back to what the save will actually keep.
            existingImageUrl: String(
                data.existingImagePreviewUrl
                || (data.temp_image_uuid ? '' : (data.imagePreviewUrl || '')),
            ),
            existingImageName: String(
                data.existingImageName
                || (data.temp_image_uuid ? '' : (data.imageName || '')),
            ),
            existingMediaUuid: String(data.existing_media_uuid || ''),
            tempMediaUuid: String(data.temp_image_uuid || ''),
            removeImage: Boolean(data.remove_image),
            uploading: false,
            imageError: '',
        };
    },

    makeTicket(questions) {
        return {
            uid: nextUid(),
            questions: questions && questions.length ? questions : [this.makeQuestion()],
        };
    },

    hydrate(seed) {
        const groups = new Map();
        seed.forEach((q) => {
            const ticket = Math.max(1, parseInt(q.ticket, 10) || 1);
            if (!groups.has(ticket)) {
                groups.set(ticket, []);
            }
            groups.get(ticket).push(this.makeQuestion(q));
        });

        const orderedKeys = [...groups.keys()].sort((a, b) => a - b);
        this.tickets = orderedKeys.map((key) => this.makeTicket(groups.get(key)));

        if (!this.tickets.length) {
            this.tickets = [this.makeTicket()];
        }
    },

    isComplete(question) {
        return question.question.trim() !== '' && question.answer.trim() !== '';
    },

    ticketIsValid(ticket) {
        return ticket.questions.some((question) => this.isComplete(question));
    },

    get questionCount() {
        return this.tickets.reduce(
            (sum, ticket) => sum + ticket.questions.filter((q) => this.isComplete(q)).length,
            0,
        );
    },

    get flatQuestions() {
        const out = [];
        this.tickets.forEach((ticket, index) => {
            ticket.questions.forEach((question) => {
                if (this.isComplete(question)) {
                    out.push({
                        uid: question.uid,
                        ticket: index + 1,
                        persistedId: question.persistedId,
                        question: question.question.trim(),
                        answer: question.answer.trim(),
                        existingMediaUuid: question.existingMediaUuid,
                        tempMediaUuid: question.tempMediaUuid,
                        removeImage: question.removeImage,
                    });
                }
            });
        });
        return out;
    },

    get titleReady() {
        return this.title.trim().length >= 3;
    },

    get isValid() {
        return this.tickets.length > 0
            && this.tickets.every((ticket) => this.ticketIsValid(ticket))
            && this.selectedGrades.length > 0
            && this.subjectId !== ''
            && this.titleReady;
    },

    addTicket() {
        if (!this.canAddTicket()) {
            return;
        }
        this.tickets.push(this.makeTicket());
        this.$nextTick(() => {
            this.scrollToLastTicket();
            this.focusQuestionLimitHint();
        });
    },

    removeTicket(index) {
        if (this.tickets.length <= 1) {
            this.tickets = [this.makeTicket()];
            return;
        }
        this.tickets.splice(index, 1);
    },

    // The plan caps the board as a whole, so a ticket that still has room can
    // be refused because the set is full.
    totalQuestionCount() {
        return this.tickets.reduce((total, ticket) => total + ticket.questions.length, 0);
    },

    atQuestionLimit() {
        return this.totalQuestionCount() >= this.maxQuestions;
    },

    canAddTicket() {
        return this.tickets.length < this.maxTickets && !this.atQuestionLimit();
    },

    canAddQuestion(ticket) {
        return ticket.questions.length < this.maxQuestionsPerTicket && !this.atQuestionLimit();
    },

    addQuestion(ticket) {
        if (!this.canAddQuestion(ticket)) {
            return;
        }
        ticket.questions.push(this.makeQuestion());
        this.$nextTick(() => this.focusQuestionLimitHint());
    },

    focusQuestionLimitHint() {
        if (!this.atQuestionLimit()) {
            return;
        }
        this.$refs.questionLimitHint?.focus({ preventScroll: true });
    },

    removeQuestion(ticket, index) {
        if (ticket.questions.length <= 1) {
            ticket.questions.splice(0, ticket.questions.length, this.makeQuestion());
            return;
        }
        ticket.questions.splice(index, 1);
    },

    /* grades + subject */
    gradeSelected(id) {
        return this.selectedGrades.includes(String(id));
    },

    gradeOtherLabel() {
        return String(this.gradeOther || '').trim();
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
    // One selection at a time (O-366): a free level clears the grades and a
    // grade clears the label, so the pair is never posted.
    confirmGradeOther() {
        const label = String(this.gradeOtherDraft || '').replace(/\s+/g, ' ').trim().slice(0, 40);

        this.gradeOther = label;

        if (label !== '') {
            this.selectedGrades = [];
        }

        this.gradeOtherOpen = false;
        this.persistDraft?.();
    },
    clearGradeOther() {
        this.gradeOther = '';
        this.gradeOtherDraft = '';
        this.gradeOtherOpen = false;
        this.persistDraft?.();
    },
    toggleGrade(id) {
        const value = String(id);
        this.gradeOther = '';
        const index = this.selectedGrades.indexOf(value);
        if (index === -1) {
            this.selectedGrades.push(value);
        } else {
            this.selectedGrades.splice(index, 1);
        }

        if (
            this.subjectId
            && this.subjectId !== 'other'
            && !this.availableSubjects.some((subject) => String(subject.id) === this.subjectId)
        ) {
            this.subjectId = '';
        }
    },

    label(key, replacements = {}) {
        return Object.entries(replacements).reduce(
            (message, [name, value]) => message.replace(`:${name}`, String(value)),
            String(this.labels[key] || key),
        );
    },

    titleIssue() {
        const title = this.title.trim();

        if (title === '') return this.label('titleRequired');
        if (title.length < 3) return this.label('titleMin');

        return this.title.length > 150 ? this.label('titleMax', { max: 150 }) : '';
    },

    descriptionIssue() {
        const value = String(this.description || '').trim();

        if (value === '') {
            return this.label('descriptionRequired');
        }

        if (value.length < 20) {
            return this.label('descriptionMin', { min: 20 });
        }

        return value.length > 300 ? this.label('descriptionMax', { max: 300 }) : '';
    },

    languageIssue() {
        return this.language === '' ? this.label('languageRequired') : '';
    },

    gradeIssue() {
        if (this.hasGradeOther()) {
            return '';
        }

        return this.selectedGrades.length === 0 ? this.label('gradeRequired') : '';
    },

    subjectIssue() {
        const subjectId = String(this.subjectId || '');

        if (subjectId === '') return this.label('subjectRequired');
        if (subjectId === 'other' || this.selectedGrades.length === 0) return '';

        return this.availableSubjects.some((subject) => String(subject.id) === subjectId) ? '' : this.label('subjectGrade');
    },

    ticketsIssue() {
        if (this.tickets.length > this.maxTickets) return this.label('maxTickets', { max: this.maxTickets });

        const complete = this.questionCount;

        if (complete < this.minQuestions) return this.label('questionsMin', { min: this.minQuestions });

        return complete > this.maxQuestions ? this.label('limitReached') : '';
    },

    ticketIssue(ticket, index) {
        if (ticket.questions.length > this.maxQuestionsPerTicket) {
            return this.label('maxQuestions', { ticket: index + 1, max: this.maxQuestionsPerTicket });
        }

        return this.ticketIsValid(ticket) ? '' : this.label('ticketIncomplete');
    },

    questionTextIssue(question) {
        const hasQuestion = question.question.trim() !== '';
        const hasAnswer = question.answer.trim() !== '';

        if (!hasQuestion && hasAnswer) return this.label('questionRequired');

        return question.question.length > 2000 ? this.label('questionMax', { max: 2000 }) : '';
    },

    answerIssue(question) {
        const hasQuestion = question.question.trim() !== '';
        const hasAnswer = question.answer.trim() !== '';

        if (hasQuestion && !hasAnswer) return this.label('answerRequired');

        return question.answer.length > 5000 ? this.label('answerMax', { max: 5000 }) : '';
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

    itemErrorKey(item, control) {
        return `${item?.uid}.${control}`;
    },

    isMarked(key) {
        return this.revealedKey !== '' && this.revealedKey === key && this.collectErrors().some((entry) => entry.key === key);
    },

    isItemMarked(item) {
        return this.revealedKey.startsWith(`${item?.uid}.`) && this.isMarked(this.revealedKey);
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

    ticketTarget(ticket, ticketIndex) {
        return {
            key: this.itemErrorKey(ticket, 'ticket'),
            order: [20, ticketIndex, -1],
            scrollTo: 'anchor',
            resolveAnchor: () => this.builderItem(ticket.uid),
            resolveFocus: () => null,
            resolveScroll: () => this.builderNode(`#${ticket.uid}-ticket-error`),
        };
    },

    questionTarget(ticketIndex, questionIndex, question, control) {
        const focus = { question: `#ticketQuestion-${question.uid}`, image: '[data-builder-control="image"]', answer: `#ticketAnswer-${question.uid}` }[control];

        return {
            key: this.itemErrorKey(question, control),
            order: [20, ticketIndex, questionIndex * 10 + ({ question: 0, image: 1, answer: 2 }[control] ?? 0)],
            resolveAnchor: () => this.builderItem(question.uid),
            resolveFocus: () => (control === 'image'
                ? this.builderItem(question.uid)?.querySelector?.(focus) || null
                : this.builderNode(focus)),
        };
    },

    collectErrors() {
        const entries = [];
        const add = (target, message) => {
            if (message) {
                entries.push({ ...target, message });
            }
        };

        add(this.fieldTarget('title', 0, '#ticketsTitle'), this.titleIssue());
        add(this.fieldTarget('description', 1, '#ticketsDescription'), this.descriptionIssue());
        add(this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), this.gradeIssue());
        add(this.fieldTarget('language', 4, '[data-builder-field="language"] button'), this.languageIssue());
        add(this.fieldTarget('subject', 5, '#subject_id'), this.subjectIssue());
        add(this.fieldTarget('tickets', 10), this.ticketsIssue());

        this.tickets.forEach((ticket, ticketIndex) => {
            add(this.ticketTarget(ticket, ticketIndex), this.ticketIssue(ticket, ticketIndex));
            ticket.questions.forEach((question, questionIndex) => {
                add(this.questionTarget(ticketIndex, questionIndex, question, 'question'), this.questionTextIssue(question));
                add(this.questionTarget(ticketIndex, questionIndex, question, 'image'), question.uploading ? this.label('imageUploading') : '');
                add(this.questionTarget(ticketIndex, questionIndex, question, 'answer'), this.answerIssue(question));
            });
        });

        return mergeServerErrors(sortBuilderErrors(entries), this.serverErrors);
    },

    nextRender() {
        return new Promise((resolve) => (typeof this.$nextTick === 'function' ? this.$nextTick(resolve) : resolve()));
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

    locateQuestion(predicate) {
        for (let ticketIndex = 0; ticketIndex < this.tickets.length; ticketIndex += 1) {
            const questionIndex = this.tickets[ticketIndex].questions.findIndex(predicate);

            if (questionIndex >= 0) {
                return { ticketIndex, questionIndex, question: this.tickets[ticketIndex].questions[questionIndex] };
            }
        }

        return null;
    },

    serverErrorTarget(key) {
        const meta = {
            title: ['title', 0, '#ticketsTitle', () => this.title],
            description: ['description', 1, '#ticketsDescription', () => this.description],
            language: ['language', 4, '[data-builder-field="language"] button', () => this.language],
            subject_id: ['subject', 5, '#subject_id', () => [this.subjectId, this.selectedGrades]],
            visibility: ['visibility', 6, '[data-builder-field="visibility"] button', () => this.visibility],
            questions: ['tickets', 10, null, () => this.flatQuestions.map((entry) => [entry.ticket, entry.question, entry.answer])],
        }[key];

        if (meta) {
            return { ...this.fieldTarget(meta[0], meta[1], meta[2]), snapshot: meta[3] };
        }

        if (key === 'grade_id' || key === 'grade_ids' || /^grade_ids\.\d+$/.test(key)) {
            return { ...this.fieldTarget('grade', 2, '[data-builder-field="grade"] button'), snapshot: () => [...this.selectedGrades] };
        }

        if (/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/.test(key)) {
            return { ...this.fieldTarget('cover', 3), snapshot: () => [this.coverPreview, this.removeCover] };
        }

        const match = key.match(/^questions\.(\d+)\.([a-z_]+)/);

        if (match && match[2] === 'ticket') {
            return { ...this.fieldTarget('tickets', 10), snapshot: () => this.flatQuestions.map((entry) => entry.ticket) };
        }

        const posted = match ? this.flatQuestions[Number(match[1])] : null;
        const located = posted ? this.locateQuestion((question) => question.uid === posted.uid) : null;

        if (!located) {
            return null;
        }

        const control = match[2] === 'answer' ? 'answer' : (match[2] === 'question' ? 'question' : 'image');
        const { question } = located;

        return {
            ...this.questionTarget(located.ticketIndex, located.questionIndex, question, control),
            snapshot: () => [question.question, question.answer, question.tempMediaUuid, question.existingMediaUuid, question.removeImage],
        };
    },

    initServerErrors(messages) {
        if (messages?.revision) {
            this.$nextTick?.(() => {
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
            this.$nextTick?.(() => {
                void this.revealError(first);
            });
        }
    },

    prepareForSubmit(event) {
        event?.preventDefault?.();

        if (this.submitting) {
            return false;
        }

        this.submissionAttempted = true;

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
        await this.coverUpload;
        await this.nextRender();

        const errors = this.collectErrors();
        if (errors.length > 0) {
            this.submitting = false;
            void this.revealError(errors[0]);
            return false;
        }

        if (!form) {
            return false;
        }

        window.HTMLFormElement.prototype.submit.call(form);

        return true;
    },

    get availableSubjects() {
        if (!this.selectedGrades.length) {
            return this.subjects;
        }
        const grades = new Set(this.selectedGrades.map(Number));
        return this.subjects.filter((subject) => {
            if (subject.id === 'other') {
                return true;
            }
            const ids = subject.grade_ids && subject.grade_ids.length
                ? subject.grade_ids
                : (subject.grade_id ? [subject.grade_id] : []);
            return ids.some((grade) => grades.has(Number(grade)));
        });
    },

    /* cover image */
    get hasCover() {
        return this.coverPreview !== '' && !this.removeCover;
    },

    onCoverChange(event) {
        const file = event.target.files && event.target.files[0];
        if (!file) {
            return;
        }
        this.releaseCoverBlob();
        this.coverName = file.name;
        this.coverMediaUuid = '';
        this.removeCover = false;
        this.coverPreview = URL.createObjectURL(file);

        if (this.coverUploadUrl) {
            const upload = this.uploadCover(file, () => this.coverUpload === upload);
            this.coverUpload = upload;
        }
    },

    async uploadCover(file, isCurrent) {
        const body = new FormData();
        body.append('image', file);

        try {
            const response = await fetch(this.coverUploadUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body,
                signal: AbortSignal.timeout?.(30000),
            });
            const payload = await response.json().catch(() => ({}));
            const mediaUuid = response.ok ? String(payload?.data?.media_uuid || '') : '';

            if (mediaUuid === '' || !isCurrent()) {
                return;
            }

            this.coverMediaUuid = mediaUuid;
            this.coverServedPreview = String(payload?.data?.preview_url || '');

            if (this.$refs.coverInput) {
                this.$refs.coverInput.value = '';
            }
        } catch (_) {
            return;
        }
    },

    clearCover() {
        this.releaseCoverBlob();
        this.coverName = '';
        this.coverPreview = '';
        this.coverMediaUuid = '';
        this.coverUpload = null;
        this.removeCover = true;
        if (this.$refs.coverInput) {
            this.$refs.coverInput.value = '';
        }
    },

    releaseCoverBlob() {
        if (this.coverPreview && this.coverPreview.startsWith('blob:')) {
            URL.revokeObjectURL(this.coverPreview);
        }
    },

    /* question image */
    hasQuestionImage(question) {
        return !question.removeImage && String(question.imageUrl || '') !== '';
    },

    async uploadQuestionImage(event, question) {
        const file = event?.target?.files?.[0];
        if (!file) return;

        question.imageError = '';

        if (!String(file.type || '').startsWith('image/') || file.size > this.imageMaxKb * 1024) {
            question.imageError = file.size > this.imageMaxKb * 1024
                ? String(this.labels.imageTooLarge || '').replace(':max', `${Math.ceil(this.imageMaxKb / 1024)} MB`)
                : String(this.labels.imageInvalid || '');
            event.target.value = '';

            return;
        }

        question.uploading = true;

        const body = new FormData();
        body.append('image', file);
        if (question.tempMediaUuid) body.append('replace_media_uuid', question.tempMediaUuid);

        const previousImage = {
            url: String(question.imageUrl || ''),
            name: String(question.imageName || ''),
            tempMediaUuid: String(question.tempMediaUuid || ''),
            removeImage: Boolean(question.removeImage),
        };
        let accepted = false;

        const restorePreviousImage = () => {
            const keptTemporary = accepted ? '' : previousImage.tempMediaUuid;

            question.tempMediaUuid = keptTemporary;
            question.imageName = keptTemporary === '' && previousImage.tempMediaUuid !== ''
                ? (previousImage.removeImage ? '' : String(question.existingImageName || ''))
                : previousImage.name;
            question.imageUrl = keptTemporary === '' && previousImage.tempMediaUuid !== ''
                ? (previousImage.removeImage ? '' : String(question.existingImageUrl || ''))
                : previousImage.url;
            question.removeImage = previousImage.removeImage;
            question.imageProcessing = false;
        };

        try {
            const response = await fetch(this.imageUploadUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body,
            });
            const payload = await response.json().catch(() => ({}));

            if (!response.ok || (!payload?.data?.preview_url && String(payload?.data?.state || '') !== 'processing')) {
                throw new Error(payload?.message || this.labels.uploadFailed || '');
            }

            accepted = true;
            question.tempMediaUuid = String(payload.data.media_uuid || '');
            question.imageUrl = String(payload.data.preview_url || '');
            question.imageName = String(payload.data.original_name || file.name || '');
            question.removeImage = false;

            if (String(payload.data.state || '') === 'processing') {
                question.imageProcessing = true;

                const watch = window.edugamesWatchTemporaryImage;
                const result = typeof watch === 'function'
                    ? await watch(this.mediaStateUrlTemplate, question.tempMediaUuid, { Accept: 'application/json' })
                    : { state: 'processing', previewUrl: '', message: '' };

                question.imageProcessing = false;

                if (result.state === 'ready') {
                    question.imageError = '';
                    question.imageUrl = result.previewUrl;
                } else if (result.state === 'processing') {
                    question.imageError = '';
                } else {
                    restorePreviousImage();
                    question.imageError = String(result.message || this.labels.uploadFailed || '');
                }
            }
        } catch (error) {
            restorePreviousImage();
            question.imageError = String(error?.message || this.labels.uploadFailed || '');
        } finally {
            question.uploading = false;
            event.target.value = '';
        }
    },

    clearQuestionImage(question) {
        question.imageUrl = '';
        question.imageName = '';
        question.tempMediaUuid = '';
        question.removeImage = true;
        question.imageError = '';
    },

    previewQuestionImage(question) {
        if (!this.hasQuestionImage(question)) return;

        window.dispatchEvent(new CustomEvent('game-image-preview', {
            detail: { url: question.imageUrl, name: question.imageName },
        }));
    },

    scrollToLastTicket() {
        const cards = this.$root.querySelectorAll('[data-ticket-card]');
        const last = cards[cards.length - 1];
        if (last) {
            last.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    },

});

/* ── Play (card grid + reveal modal) ─────────────────────────────────────── */
window.ticketsGame = (boot = {}) => ({
    tickets: Array.isArray(boot.tickets) ? boot.tickets : [],
    tone(number) {
        return ticketTone(number);
    },
    storageKey: String(boot.storageKey || ''),
    homeUrl: String(boot.homeUrl || '/'),
    goHome() {
        goHomeOrBack(this.homeUrl);
    },
    opened: {},
    revealed: {},
    modalOpen: false,
    resetConfirmOpen: false,
    activeTicket: null,
    zoom: 100,
    isFullscreen: false,
    releaseModalFocus: null,
    allOpened: false,
    resultWindow: null,
    board: null,

    init() {
        this.board = this.$root;
        this.loadOpened();
        this.zoom = storedZoom();
        this.applyZoom();
        document.addEventListener('fullscreenchange', () => {
            this.isFullscreen = Boolean(document.fullscreenElement);
        });
        createSettingsCard({
            cluster: this.board.querySelector('#tkViewControls'),
            toggle: this.board.querySelector('#tkViewSettingsBtn'),
            panel: this.board.querySelector('#tkViewPanel'),
        });
        this.resultWindow = createResultWindow(this.board.querySelector('#tkResultWindow'), {
            confetti: true,
            onClose: () => this.$refs.resetButton.focus({ preventScroll: true }),
        });
        bindPressFeedback(this.board, '.tk-card');
    },

    applyZoom() {
        this.board?.style.setProperty('--tk-card-scale', String(this.zoom / 100));

        const label = this.board?.querySelector('#tkZoomLabel');

        if (label) {
            label.textContent = `${this.zoom}%`;
        }
    },

    get canZoomIn() {
        return this.zoom < ZOOM_MAX;
    },

    get canZoomOut() {
        return this.zoom > ZOOM_MIN;
    },

    setZoom(value) {
        this.zoom = clampZoom(value);
        this.applyZoom();

        try {
            localStorage.setItem(ZOOM_KEY, String(this.zoom));
        } catch (error) {
            /* ignore quota / privacy-mode errors */
        }
    },

    zoomIn() {
        this.setZoom(this.zoom + 10);
    },

    zoomOut() {
        this.setZoom(this.zoom - 10);
    },

    async toggleFullscreen() {
        try {
            if (document.fullscreenElement) {
                await document.exitFullscreen();
            } else {
                await document.documentElement.requestFullscreen();
            }
        } catch (error) {
            /* A refused request leaves the game running in the window. */
        }

        this.isFullscreen = Boolean(document.fullscreenElement);
    },

    get totalCount() {
        return this.tickets.length;
    },

    get openedCount() {
        return Object.keys(this.opened).length;
    },

    get activeQuestionCount() {
        return this.activeTicket?.questions?.length ?? 0;
    },

    isOpened(id) {
        return !!this.opened[id];
    },

    openTicket(ticket) {
        this.activeTicket = ticket;
        this.revealed = {};
        this.modalOpen = true;

        this.$nextTick(() => {
            this.releaseModalFocus = trapDialogFocus(this.$refs.ticketDialog, {
                onEscape: () => this.closeModal(),
            });
        });

        if (!this.opened[ticket.id]) {
            this.opened[ticket.id] = true;
            this.allOpened = this.tickets.every(({ id }) => this.isOpened(id));
            this.saveOpened();
        }
    },

    closeModal() {
        if (!this.modalOpen) return;

        this.modalOpen = false;
        this.activeTicket = null;

        if (typeof this.releaseModalFocus === 'function') {
            this.releaseModalFocus();
            this.releaseModalFocus = null;
        }

        if (this.allOpened) {
            this.allOpened = false;
            this.showResult();
        }
    },

    showResult() {
        this.resultWindow?.open({
            tone: 'won',
            title: boot.finishedTitle,
            message: boot.finishedText,
            facts: { opened: this.totalCount },
        });
    },

    playAgain() {
        this.resultWindow?.close();
        this.resetOpened();
        this.$nextTick(() => this.board.querySelector('.tk-card')?.focus({ preventScroll: true }));
    },

    toggleAnswer(index) {
        this.revealed[index] = !this.revealed[index];
    },

    isRevealed(index) {
        return !!this.revealed[index];
    },

    openResetConfirm() {
        this.resetConfirmOpen = true;
    },

    closeResetConfirm() {
        this.resetConfirmOpen = false;
    },

    confirmReset() {
        this.resetConfirmOpen = false;
        this.resetOpened();
    },

    resetOpened() {
        this.opened = {};
        this.saveOpened();
    },

    loadOpened() {
        if (!this.storageKey) {
            return;
        }
        try {
            const raw = localStorage.getItem(this.storageKey);
            if (!raw) {
                return;
            }

            // Older builds stored a bare id array; the stamped object shape is
            // what the prune pass needs, so both are accepted on read.
            const parsed = JSON.parse(raw);
            const ids = Array.isArray(parsed) ? parsed : (parsed?.ids ?? []);
            const next = {};

            ids.forEach((id) => {
                next[id] = true;
            });

            this.opened = next;
        } catch (error) {
            this.opened = {};
        }
    },

    saveOpened() {
        if (!this.storageKey) {
            return;
        }
        try {
            localStorage.setItem(
                this.storageKey,
                JSON.stringify(stampedPayload({ ids: Object.keys(this.opened) })),
            );
            pruneNamespacedKeys('edugames:tickets:opened:', 5, this.storageKey);
        } catch (error) {
            /* ignore quota / privacy-mode errors */
        }
    },
});
